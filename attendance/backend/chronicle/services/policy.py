"""Versioned working-time policies (phase 1, clean-room addition).

Pure Python: no database or web imports, so the resolution rules can be tested without
PostgreSQL. The database adapter lives in ``chronicle.services.policy_store``.

Why a new layer instead of editing ``shift`` / ``work_pattern``:

* Editing a shift rewrites the meaning of every past day that used it. A version keeps the
  old hours and adds a new ones with an effective range, so Ramadan (shorter days), a one-day
  change and a temporary site schedule never rewrite history.
* A version is immutable once published: it is ``draft`` while being edited, ``active`` when
  it may be used and ``archived`` when replaced. Only ``active`` versions take part in
  resolution, and only inside their ``effective_from`` / ``effective_to`` range.

Resolution priority for one (employee, day):

1. a one-day ``ShiftOverride`` (highest, handled by ``services/schedules.py``);
2. the best ``WorkPolicyAssignment`` whose version is active and effective on that day —
   employee, then designation, then department, then company; inside one level the latest
   ``valid_from`` wins;
3. the older ``WorkPattern`` / ``WorkPatternAssignment`` tables;
4. no schedule.

A version without a row for a weekday means "no shift that weekday"; the version's
``weekly_rest_day`` says which weekday is the rest day (Article 62).
"""

from __future__ import annotations

from dataclasses import dataclass

from chronicle.jalali.dates import weekday

DRAFT, ACTIVE, ARCHIVED = "draft", "active", "archived"
POLICY_VERSION_STATUSES = (DRAFT, ACTIVE, ARCHIVED)

TARGET_EMPLOYEE, TARGET_DESIGNATION, TARGET_DEPARTMENT, TARGET_COMPANY = (
	"employee",
	"designation",
	"department",
	"company",
)
POLICY_ASSIGNMENT_TARGETS = (TARGET_EMPLOYEE, TARGET_DESIGNATION, TARGET_DEPARTMENT, TARGET_COMPANY)

# Lower sorts first: a personal rule beats a designation, a department or the company.
_TARGET_RANK = {
	TARGET_EMPLOYEE: 0,
	TARGET_DESIGNATION: 1,
	TARGET_DEPARTMENT: 2,
	TARGET_COMPANY: 3,
}

POLICY_SOURCE = "policy"


@dataclass(frozen=True)
class PolicyDay:
	"""One weekday of a version: the shift to work, or no shift (day off)."""

	weekday: int  # 0 = Saturday ... 6 = Friday
	shift_id: int | None = None


@dataclass(frozen=True)
class PolicyVersion:
	"""An immutable set of weekly rules with an effective date range."""

	id: int
	policy_id: int
	version_no: int
	status: str = DRAFT
	effective_from: str = ""
	effective_to: str | None = None
	weekly_rest_day: int | None = 6
	days: tuple[PolicyDay, ...] = ()

	@property
	def active(self) -> bool:
		return self.status == ACTIVE

	def covers(self, jdate: str) -> bool:
		"""True when the version may be used on this Jalali day (string dates compare)."""
		return self.active and self.effective_from <= jdate and (
			self.effective_to is None or jdate <= self.effective_to
		)

	def day(self, jdate: str) -> PolicyDay:
		"""The rule for this weekday: its row, or no shift when the weekday has no row."""
		wd = weekday(jdate)
		for row in self.days:
			if row.weekday == wd:
				return row
		return PolicyDay(weekday=wd)

	def is_rest_day(self, jdate: str) -> bool:
		"""Article 62: the version's weekly rest day, like a work pattern's rest day."""
		return self.weekly_rest_day is not None and weekday(jdate) == self.weekly_rest_day


@dataclass(frozen=True)
class PolicyAssignment:
	"""A version given to one person, a designation, a department or the whole company."""

	id: int
	target_type: str
	version_id: int
	valid_from: str
	valid_to: str | None = None
	employee_id: int | None = None
	designation_id: int | None = None
	department_id: int | None = None

	def covers(self, jdate: str) -> bool:
		return self.valid_from <= jdate and (self.valid_to is None or jdate <= self.valid_to)

	def applies_to(self, employee_id: int, department_id: int | None, designation_ids: set[int]) -> bool:
		if self.target_type == TARGET_EMPLOYEE:
			return self.employee_id == employee_id
		if self.target_type == TARGET_DESIGNATION:
			return self.designation_id in designation_ids
		if self.target_type == TARGET_DEPARTMENT:
			return self.department_id is not None and self.department_id == department_id
		if self.target_type == TARGET_COMPANY:
			return True
		return False


@dataclass(frozen=True)
class PolicyMatch:
	"""The version and weekday rule that apply to one person on one day."""

	assignment: PolicyAssignment
	version: PolicyVersion
	rule: PolicyDay
	jdate: str = ""

	@property
	def shift_id(self) -> int | None:
		return self.rule.shift_id

	@property
	def rest_day(self) -> bool:
		return self.version.is_rest_day(self.jdate)


class PolicyBook:
	"""Active versions and their assignments, resolved without touching the database."""

	def __init__(self, versions=(), assignments=()):
		self._versions: dict[int, PolicyVersion] = {v.id: v for v in versions}
		self.assignments: tuple[PolicyAssignment, ...] = tuple(assignments)

	def version(self, version_id: int) -> PolicyVersion | None:
		return self._versions.get(version_id)

	def candidates(
		self, jdate: str, employee_id: int, department_id: int | None = None, designation_ids=()
	) -> list[PolicyAssignment]:
		"""Assignments that apply on this day, best first: specific target, then newest."""
		held = set(designation_ids)
		by_rank: dict[int, list[PolicyAssignment]] = {}
		for a in self.assignments:
			version = self._versions.get(a.version_id)
			if not a.covers(jdate) or version is None or not version.covers(jdate):
				continue
			if not a.applies_to(employee_id, department_id, held):
				continue
			by_rank.setdefault(_TARGET_RANK.get(a.target_type, 99), []).append(a)
		out: list[PolicyAssignment] = []
		for rank in sorted(by_rank):
			# Inside one level the latest valid_from (then id) wins.
			out.extend(sorted(by_rank[rank], key=lambda a: (a.valid_from, a.id), reverse=True))
		return out

	def match(
		self, jdate: str, employee_id: int, department_id: int | None = None, designation_ids=()
	) -> PolicyMatch | None:
		"""The schedule a versioned policy gives this person on this day, if any."""
		usable = self.candidates(jdate, employee_id, department_id, designation_ids)
		if not usable:
			return None
		assignment = usable[0]
		version = self._versions[assignment.version_id]
		return PolicyMatch(assignment=assignment, version=version, rule=version.day(jdate), jdate=jdate)

	def preview(self, jdate: str, employee_id: int, department_id: int | None = None, designation_ids=()) -> dict:
		"""A plain-dict explanation for the API and the PWA preview."""
		match = self.match(jdate, employee_id, department_id, designation_ids)
		if match is None:
			return {"jdate": jdate, "matched": False}
		return {
			"jdate": jdate,
			"matched": True,
			"policy_id": match.version.policy_id,
			"version_id": match.version.id,
			"version_no": match.version.version_no,
			"effective_from": match.version.effective_from,
			"effective_to": match.version.effective_to,
			"assignment_id": match.assignment.id,
			"source": match.assignment.target_type,
			"weekday": match.rule.weekday,
			"shift_id": match.rule.shift_id,
			"rest_day": match.rest_day,
		}

"""Database adapter for ``services/policy.py``.

Loads the versioned policies once per calculator and hands plain dataclasses to the pure
resolver, so the rules themselves stay testable without PostgreSQL. Also owns the small
workflow the generic table layer cannot express: publishing a version and the recalculation
a policy change needs.
"""

from __future__ import annotations

from sqlalchemy import select
from sqlalchemy.orm import Session

from chronicle.db.models import (
	Employee,
	WorkPolicy,
	WorkPolicyAssignment,
	WorkPolicyDay,
	WorkPolicyVersion,
)
from chronicle.i18n import _
from chronicle.jalali.dates import add_days, iter_days
from chronicle.services import access, audit
from chronicle.services.errors import Conflict, ValidationError
from chronicle.services.policy import (
	ACTIVE,
	PolicyAssignment,
	PolicyBook,
	PolicyDay,
	PolicyMatch,
	PolicyVersion,
)

RECALC_LOOKBACK_DAYS = 366  # same horizon as services/resources.py


def _version_row(row: WorkPolicyVersion, days: list[WorkPolicyDay]) -> PolicyVersion:
	return PolicyVersion(
		id=row.id,
		policy_id=row.work_policy_id,
		version_no=row.version_no,
		status=row.status,
		effective_from=row.effective_from,
		effective_to=row.effective_to,
		weekly_rest_day=row.weekly_rest_day,
		days=tuple(
			PolicyDay(weekday=d.weekday, shift_id=d.shift_id) for d in sorted(days, key=lambda d: d.weekday)
		),
	)


def _assignment_row(row: WorkPolicyAssignment) -> PolicyAssignment:
	return PolicyAssignment(
		id=row.id,
		target_type=row.target_type,
		version_id=row.work_policy_version_id,
		valid_from=row.valid_from,
		valid_to=row.valid_to,
		employee_id=row.employee_id,
		designation_id=row.designation_id,
		department_id=row.department_id,
	)


class PolicyStore:
	"""One session's view of the versioned policies, cached for a whole calculation run."""

	def __init__(self, session: Session):
		self.session = session
		self._book: PolicyBook | None = None
		self._employees: dict[int, Employee] = {}

	# loading -------------------------------------------------------------------------

	def book(self) -> PolicyBook:
		if self._book is None:
			versions = list(
				self.session.scalars(
					select(WorkPolicyVersion)
					.join(WorkPolicy, WorkPolicyVersion.work_policy_id == WorkPolicy.id)
					.where(WorkPolicyVersion.status == ACTIVE, WorkPolicy.active.is_(True))
				)
			)
			days: dict[int, list[WorkPolicyDay]] = {v.id: [] for v in versions}
			if versions:
				for d in self.session.scalars(
					select(WorkPolicyDay).where(
						WorkPolicyDay.work_policy_version_id.in_([v.id for v in versions])
					)
				):
					days[d.work_policy_version_id].append(d)
			assignments = list(self.session.scalars(select(WorkPolicyAssignment)))
			self._book = PolicyBook(
				versions=[_version_row(v, days[v.id]) for v in versions],
				assignments=[_assignment_row(a) for a in assignments],
			)
		return self._book

	def reload(self) -> None:
		self._book = None

	def _employee(self, employee_id: int) -> Employee | None:
		if employee_id not in self._employees:
			self._employees[employee_id] = self.session.get(Employee, employee_id)
		return self._employees[employee_id]

	# resolution ----------------------------------------------------------------------

	def match(self, employee_id: int, jdate: str) -> PolicyMatch | None:
		"""The versioned policy for one person and day, or None to use the old pattern."""
		emp = self._employee(employee_id)
		if emp is None:
			return None
		designations = access.designations_on(self.session, employee_id, jdate)
		return self.book().match(
			jdate,
			employee_id,
			department_id=emp.department_id,
			designation_ids=designations,
		)

	# workflow --------------------------------------------------------------------------

	def publish(self, version_id: int, actor: access.Actor, reason: str | None = None) -> WorkPolicyVersion:
		"""Make a draft version usable. Its effective range decides where it applies."""
		row = self.session.get(WorkPolicyVersion, version_id)
		if row is None:
			raise ValidationError(_("Work policy version not found"))
		if row.status == ACTIVE:
			raise Conflict(_("This policy version is already active"))
		validate_version(row)
		row.status = ACTIVE
		self.session.flush()
		audit.log(self.session, "work-policy-version", row.id, "publish", actor.user_id, reason)
		self.reload()
		return row

	def archive(self, version_id: int, actor: access.Actor, reason: str | None = None) -> WorkPolicyVersion:
		"""Withdraw a version: its days fall back to the older work pattern."""
		row = self.session.get(WorkPolicyVersion, version_id)
		if row is None:
			raise ValidationError(_("Work policy version not found"))
		row.status = "archived"
		self.session.flush()
		audit.log(self.session, "work-policy-version", row.id, "archive", actor.user_id, reason)
		self.reload()
		return row


def affected_days(version: WorkPolicyVersion, lookback: int = RECALC_LOOKBACK_DAYS) -> list[str]:
	"""Jalali days whose calculation may change when a version is edited or published."""
	start = version.effective_from
	end = version.effective_to or add_days(start, lookback)
	return list(iter_days(start, end))


def validate_version(row: WorkPolicyVersion) -> None:
	"""A version needs a sane range and at most one rule per weekday."""
	if not row.effective_from:
		raise ValidationError(_("Effective from is required"))
	if row.effective_to and row.effective_to < row.effective_from:
		raise ValidationError(_("The end date is before the start date"))
	if row.weekly_rest_day is not None and not 0 <= row.weekly_rest_day <= 6:
		raise ValidationError(_("The weekly rest day must be between 0 and 6"))
	seen: set[int] = set()
	for d in row.days:
		if d.weekday in seen:
			raise ValidationError(_("Each weekday can appear once"))
		seen.add(d.weekday)

"""Database-independent regressions for the policy/schedule/API integration.

The pure policy tests prove the matching rules.  These tests prove that the production
callers actually pass the same policy store through the production resolver and preview.
"""

from __future__ import annotations

from datetime import time
from types import SimpleNamespace

from chronicle.api.routes import admin
from chronicle.db.models import (
	Employee,
	Shift,
	WorkPolicy,
	WorkPolicyAssignment,
	WorkPolicyDay,
	WorkPolicyVersion,
)
from chronicle.engine.model import Shift as EngineShift
from chronicle.jalali.dates import weekday
from chronicle.services import attendance, schedules
from chronicle.services.policy import (
	ACTIVE,
	PolicyAssignment,
	PolicyDay,
	PolicyMatch,
	PolicyVersion,
)
from chronicle.services.policy_store import PolicyStore

TODAY = "1405/07/14"  # Tuesday, weekday 3


def _shift(shift_id: int, start: time, end: time):
	return SimpleNamespace(
		id=shift_id,
		name=f"Shift {shift_id}",
		start_time=start,
		end_time=end,
		latest_start_time=None,
		required_minutes=None,
		shift_type="fixed",
		segments=[],
		break_minutes=0,
		grace_late_minutes=0,
		grace_early_minutes=0,
		overtime_after_minutes=0,
	)


class FakeSession:
	"""Just enough session behavior for ScheduleResolver's no-pattern path."""

	def __init__(self, shifts, override=None):
		self.shifts = shifts
		self.override = override

	def scalar(self, _statement):
		return self.override

	def get(self, model, row_id):
		if model is Employee:
			return SimpleNamespace(id=row_id, department_id=9)
		if model is Shift:
			return self.shifts.get(row_id)
		return None

	def scalars(self, _statement):
		return []


class FakePolicyStore:
	def __init__(self, match=None):
		self._match = match

	def match(self, employee_id, jdate):
		return self._match


def _match(shift_id: int) -> PolicyMatch:
	version = PolicyVersion(
		id=20,
		policy_id=10,
		version_no=1,
		status=ACTIVE,
		effective_from="1405/01/01",
		weekly_rest_day=6,
		days=(PolicyDay(weekday=weekday(TODAY), shift_id=shift_id),),
	)
	assignment = PolicyAssignment(
		id=1, target_type="company", version_id=version.id, valid_from="1405/01/01"
	)
	return PolicyMatch(assignment, version, version.day(TODAY), TODAY)


def _resolver(monkeypatch, session, store):
	# The old pattern is deliberately absent; this makes the policy path unambiguous.
	monkeypatch.setattr(schedules, "designations_on", lambda *_args: [])
	return schedules.ScheduleResolver(session, store)


def test_calculator_and_resolver_share_the_policy_store():
	calc = attendance.Calculator(FakeSession({}), TODAY)
	assert calc.schedules.policy is calc.policy


def test_resolver_uses_policy_instead_of_the_older_pattern(monkeypatch):
	shifts = {1: _shift(1, time(8), time(14))}
	store = FakePolicyStore(_match(1))
	resolver = _resolver(monkeypatch, FakeSession(shifts), store)
	resolved = resolver.resolve(5, TODAY)
	assert resolved.source == schedules.POLICY_SOURCE
	assert resolved.shift_id == 1 and resolved.policy_version_id == 20
	assert isinstance(resolved.shift, EngineShift) and resolved.shift.start == 480


def test_one_day_override_still_outranks_a_matching_policy(monkeypatch):
	shifts = {1: _shift(1, time(8), time(14)), 2: _shift(2, time(9), time(15))}
	store = FakePolicyStore(_match(1))
	override = SimpleNamespace(shift_id=2)
	resolver = _resolver(monkeypatch, FakeSession(shifts, override), store)
	resolved = resolver.resolve(5, TODAY)
	assert resolved.source == schedules.OVERRIDE
	assert resolved.shift_id == 2 and resolved.policy_version_id is None
	assert resolved.shift.start == 540


def test_admin_preview_uses_the_same_resolver_and_honors_override(monkeypatch):
	shifts = {1: _shift(1, time(8), time(14)), 2: _shift(2, time(9), time(15))}
	store = FakePolicyStore(_match(1))
	db = FakeSession(shifts)
	monkeypatch.setattr(admin.policy_store, "PolicyStore", lambda _db: store)
	monkeypatch.setattr(schedules, "designations_on", lambda *_args: [])

	# No override: the preview returns the version and shift details.
	preview = admin.preview_policy_schedule(5, TODAY, None, db)
	assert preview["matched"] is True and preview["version_id"] == 20
	assert preview["shift"]["start"] == "08:00"

	# An override wins even though the policy store still has a match.
	db.override = SimpleNamespace(shift_id=2)
	preview = admin.preview_policy_schedule(5, TODAY, None, db)
	assert preview["matched"] is False and preview["source"] == schedules.OVERRIDE
	assert preview["shift_id"] == 2


def test_postgresql_policy_resolution_calculator_and_parent_switch(org):
	"""The same path runs against PostgreSQL when the scratch database is available."""
	db = org.db
	ramadan_day = "1405/09/10"
	short = Shift(name="Policy test short", start_time=time(8), end_time=time(14))
	db.add(short)
	db.flush()
	policy = WorkPolicy(name="Policy test family", active=True)
	db.add(policy)
	db.flush()
	version = WorkPolicyVersion(
		work_policy_id=policy.id,
		version_no=1,
		status=ACTIVE,
		effective_from="1405/09/01",
		effective_to="1405/09/30",
		weekly_rest_day=6,
		days=[WorkPolicyDay(weekday=weekday(ramadan_day), shift_id=short.id)],
	)
	db.add(version)
	db.flush()
	db.add(
		WorkPolicyAssignment(
			target_type="company",
			work_policy_version_id=version.id,
			valid_from="1405/09/01",
			valid_to="1405/09/30",
		)
	)
	db.flush()

	resolved = schedules.ScheduleResolver(db, PolicyStore(db)).resolve(org.employee.id, ramadan_day)
	assert resolved.source == schedules.POLICY_SOURCE
	assert resolved.shift_id == short.id and resolved.policy_version_id == version.id

	policy.active = False
	db.flush()
	fallback = schedules.ScheduleResolver(db, PolicyStore(db)).resolve(org.employee.id, ramadan_day)
	assert fallback.source != schedules.POLICY_SOURCE
	assert fallback.policy_version_id is None

	policy.active = True
	db.flush()
	calculator = attendance.Calculator(db, "1405/09/30")
	_result, values, _leaves = calculator.run(org.employee, ramadan_day)
	assert values["policy_version_id"] == version.id
	assert values["shift_id"] == short.id

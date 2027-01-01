"""Resolution of versioned working-time policies (pure Python, no database)."""

from chronicle.services.policy import (
	ACTIVE,
	DRAFT,
	PolicyAssignment,
	PolicyBook,
	PolicyDay,
	PolicyVersion,
)

# Weekdays follow chronicle.jalali.dates: 0 = Saturday ... 6 = Friday.
TUESDAY = "1405/07/14"  # weekday 3
WEDNESDAY = "1405/07/15"  # weekday 4
FRIDAY = "1405/08/01"  # weekday 6
RAMADAN_DAY = "1405/09/10"  # a Tuesday inside Ramadan (month 09)


def version(version_id=1, policy_id=10, status=ACTIVE, start="1405/01/01", end=None, rest=6, days=()):
	return PolicyVersion(
		id=version_id,
		policy_id=policy_id,
		version_no=version_id,
		status=status,
		effective_from=start,
		effective_to=end,
		weekly_rest_day=rest,
		days=tuple(days),
	)


def assignment(assignment_id=1, target="company", version_id=1, start="1405/01/01", end=None, **kw):
	return PolicyAssignment(
		id=assignment_id,
		target_type=target,
		version_id=version_id,
		valid_from=start,
		valid_to=end,
		**kw,
	)


def test_version_applies_only_inside_its_range_and_while_active():
	v = version(start="1405/09/01", end="1405/09/30")  # Ramadan
	assert not v.covers("1405/08/29")
	assert v.covers("1405/09/01")
	assert v.covers("1405/09/30")
	assert not v.covers("1405/10/01")
	assert not version(status=DRAFT).covers(TUESDAY)


def test_weekday_rule_and_rest_day_come_from_the_version():
	v = version(days=(PolicyDay(weekday=3, shift_id=7), PolicyDay(weekday=4, shift_id=8)), rest=6)
	book = PolicyBook(versions=[v], assignments=[assignment()])
	match = book.match(TUESDAY, employee_id=5)
	assert match.shift_id == 7 and not match.rest_day
	assert book.match(WEDNESDAY, employee_id=5).shift_id == 8
	# Friday has no row: no shift, and it is the version's weekly rest day.
	friday = book.match(FRIDAY, employee_id=5)
	assert friday.shift_id is None and friday.rest_day


def test_a_personal_assignment_beats_designation_department_and_company():
	book = PolicyBook(
		versions=[version(1), version(2), version(3), version(4)],
		assignments=[
			assignment(1, "company", 1),
			assignment(2, "department", 2, department_id=9),
			assignment(3, "designation", 3, designation_id=4),
			assignment(4, "employee", 4, employee_id=5),
		],
	)
	assert book.match(TUESDAY, employee_id=5, department_id=9, designation_ids={4}).version.id == 4
	# Another person of the same department and designation gets the designation rule.
	assert book.match(TUESDAY, employee_id=6, department_id=9, designation_ids={4}).version.id == 3
	# Another department, same designation: still the designation rule.
	assert book.match(TUESDAY, employee_id=6, department_id=10, designation_ids={4}).version.id == 3
	# No designation and another department: the department rule does not apply.
	assert book.match(TUESDAY, employee_id=6, department_id=11).version.id == 1


def test_within_one_level_the_latest_valid_from_wins():
	book = PolicyBook(
		versions=[version(1), version(2)],
		assignments=[
			assignment(1, "department", 1, start="1405/01/01", department_id=9),
			assignment(2, "department", 2, start="1405/09/01", department_id=9),
		],
	)
	assert book.match("1405/08/01", employee_id=5, department_id=9).version.id == 1
	assert book.match(RAMADAN_DAY, employee_id=5, department_id=9).version.id == 2


def test_draft_or_out_of_range_versions_are_skipped_not_fatal():
	book = PolicyBook(
		versions=[version(1, status=DRAFT), version(2, start="1405/09/01", end="1405/09/30")],
		assignments=[assignment(1, "company", 1), assignment(2, "company", 2)],
	)
	assert book.match("1405/08/01", employee_id=5) is None
	assert book.match(RAMADAN_DAY, employee_id=5).version.id == 2


def test_assignment_valid_range_is_respected():
	book = PolicyBook(
		versions=[version(1)],
		assignments=[assignment(1, "employee", 1, start="1405/09/01", end="1405/09/30", employee_id=5)],
	)
	assert book.match("1405/08/01", employee_id=5) is None
	assert book.match(TUESDAY, employee_id=5) is None  # outside September
	assert book.match(RAMADAN_DAY, employee_id=5).version.id == 1


def test_preview_explains_the_match():
	book = PolicyBook(
		versions=[version(1, days=(PolicyDay(weekday=3, shift_id=7),))],
		assignments=[assignment(1, "company", 1)],
	)
	preview = book.preview(TUESDAY, employee_id=5)
	assert preview["matched"] is True
	assert preview["version_id"] == 1 and preview["shift_id"] == 7
	assert preview["source"] == "company" and preview["rest_day"] is False
	assert book.preview("1404/12/01", employee_id=5)["matched"] is False  # before the version starts

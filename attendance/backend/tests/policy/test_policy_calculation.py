"""A versioned policy changes the calculation of its own days only (pure engine test).

This is the Ramadan case: the normal shift is replaced by a shorter one for the days of the
month, and days outside the effective range keep the old shift and therefore the old result.
"""

from chronicle.engine.daily import calculate_day
from chronicle.engine.model import Day, Shift
from chronicle.jalali.dates import weekday
from chronicle.services.policy import ACTIVE, PolicyAssignment, PolicyBook, PolicyDay, PolicyVersion
from tests.engine.helpers import hm, punches

NORMAL = Shift(
	"Normal",
	start=hm("08:00"),
	end=hm("16:30"),
	breaks=((hm("12:30"), hm("13:10")),),
	grace_late=5,
	grace_early=5,
)  # 470 minutes of work
RAMADAN = Shift("Ramadan", start=hm("08:00"), end=hm("14:00"))  # 360 minutes, no break

SHIFTS = {1: NORMAL, 2: RAMADAN}


def book():
	version = PolicyVersion(
		id=20,
		policy_id=10,
		version_no=1,
		status=ACTIVE,
		effective_from="1405/09/01",
		effective_to="1405/09/30",
		weekly_rest_day=6,
		days=(PolicyDay(weekday=3, shift_id=2), PolicyDay(weekday=4, shift_id=2)),
	)
	assignment = PolicyAssignment(
		id=1, target_type="company", version_id=20, valid_from="1405/09/01", valid_to="1405/09/30"
	)
	return PolicyBook(versions=[version], assignments=[assignment])


def calculate(jdate: str, rules):
	"""The same path the calculator uses: policy first, then the engine with that shift."""
	match = book().match(jdate, employee_id=5)
	if match is None:
		shift = NORMAL  # no policy: the older work pattern applies
	else:
		shift = SHIFTS.get(match.shift_id)  # None = no shift that weekday
	return calculate_day(
		Day(jdate=jdate, weekday=weekday(jdate), day_type="workday", rest_day=bool(match and match.rest_day)),
		shift,
		punches("08:00", "14:00"),
		rules,
	)


def test_ramadan_day_uses_the_short_shift(rules):
	result = calculate("1405/09/10", rules)  # a Tuesday inside Ramadan
	assert result.shift == "Ramadan"
	assert result.required_minutes == 360
	assert result.credited_minutes == 360
	assert result.late_minutes == 0 and result.early_leave_minutes == 0
	assert result.absence_minutes == 0


def test_days_outside_the_range_keep_the_normal_shift(rules):
	before = calculate("1405/08/10", rules)
	after = calculate("1405/10/10", rules)
	for result in (before, after):
		assert result.shift == "Normal"
		assert result.required_minutes == 470
		# Leaving at 14:00 is early leave against the normal 16:30 end.
		assert result.early_leave_minutes == 150

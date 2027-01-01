"""Virdi CSV exports become raw punches; ZKTeco stays the primary device source."""

from chronicle.devices.base import IN, OUT, UNKNOWN, adapter_priority
from chronicle.devices.file_import import VIRDI_CSV, parse_rows, read_table

# Persian headers, semicolon delimiter, Persian digits, Jalali dates.
PERSIAN = """کد پرسنلی;تاریخ;ساعت;وضعیت
101;۱۴۰۵/۰۹/۱۰;۷:۵۸;ورود
101;1405/09/10;14:01:02;خروج
102;1405/09/10;08:10;
""".encode()

# English headers, comma delimiter, Gregorian date and time in one column.
ENGLISH = b"""User ID,Date Time,Direction
7,2026-12-01 07:58:11,In
7,2026-12-01 14:01:02,Out
"""


def test_persian_headers_are_detected_and_persian_digits_are_read():
	result = parse_rows(read_table(PERSIAN, VIRDI_CSV), {"file_format": VIRDI_CSV})
	assert not result.errors
	first, second, third = result.punches
	assert (first.device_user_id, first.jdate, first.time, first.direction) == (
		"101",
		"1405/09/10",
		"07:58:00",
		IN,
	)
	assert second.direction == OUT and second.time == "14:01:02"
	assert third.direction == UNKNOWN


def test_english_headers_and_a_combined_datetime_column():
	result = parse_rows(read_table(ENGLISH, VIRDI_CSV), {"file_format": VIRDI_CSV})
	assert not result.errors
	first, second = result.punches
	assert (first.device_user_id, first.jdate, first.time, first.direction) == (
		"7",
		"1405/09/10",
		"07:58:11",
		IN,
	)
	assert first.device_timestamp is not None
	assert second.direction == OUT


def test_bad_rows_are_reported_not_raised():
	content = "User ID,Date,Time\n7,not-a-date,08:00\n".encode()
	result = parse_rows(read_table(content, VIRDI_CSV), {"file_format": VIRDI_CSV})
	assert not result.punches
	assert len(result.errors) == 1 and result.errors[0].startswith("row 2:")


def test_zkteco_is_the_primary_device_source():
	# ZKTeco polls first; file-based sources (including Virdi CSV) come later.
	assert adapter_priority("zkteco") == 0
	assert adapter_priority("file_import") > adapter_priority("zkteco")
	assert adapter_priority("unknown-brand") == 100

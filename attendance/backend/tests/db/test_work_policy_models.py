"""The phase 1 tables exist in the metadata with the names the migration creates."""

from chronicle.db.base import Base
from chronicle.db import models  # noqa: F401  (registers every table)


def _table(name: str):
	return Base.metadata.tables[name]


def test_policy_tables_are_registered():
	for name in (
		"work_policy",
		"work_policy_version",
		"work_policy_day",
		"work_policy_assignment",
	):
		assert name in Base.metadata.tables


def test_version_has_an_effective_range_and_a_rest_day():
	columns = _table("work_policy_version").columns
	for name in ("effective_from", "effective_to", "weekly_rest_day", "status", "version_no"):
		assert name in columns
	assert columns["effective_to"].nullable
	assert columns["status"].server_default.arg == "draft"


def test_policy_day_has_one_row_per_weekday():
	table = _table("work_policy_day")
	assert {"work_policy_version_id", "weekday", "shift_id"} <= set(table.columns.keys())
	assert any(
		constraint.__class__.__name__ == "UniqueConstraint"
		and [c.name for c in constraint.columns] == ["work_policy_version_id", "weekday"]
		for constraint in table.constraints
	)


def test_assignment_targets_match_their_column():
	table = _table("work_policy_assignment")
	checks = " ".join(str(c.sqltext) for c in table.constraints if c.__class__.__name__ == "CheckConstraint")
	assert "target_type = 'employee'" in checks
	assert "valid_to IS NULL OR valid_to >= valid_from" in checks


def test_daily_attendance_records_the_policy_version():
	column = _table("daily_attendance").columns["policy_version_id"]
	assert column.nullable
	assert [fk.target_fullname for fk in column.foreign_keys] == ["work_policy_version.id"]


def test_virdi_csv_is_a_supported_import_format():
	table = _table("punch_import_template")
	checks = " ".join(str(c.sqltext) for c in table.constraints if c.__class__.__name__ == "CheckConstraint")
	assert "virdi_csv" in checks

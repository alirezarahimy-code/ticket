"""versioned working-time policies (phase 1, clean-room addition)

``work_policy`` is a named schedule family, ``work_policy_version`` an immutable set of
weekly rules with an effective Jalali date range and a draft/active/archived status, and
``work_policy_day`` the shift of each weekday (no row = no shift that weekday). A
``work_policy_assignment`` gives a version to one employee, a designation, a department or
the whole company inside its own valid range. ``daily_attendance.policy_version_id`` records
which version produced a day, so history stays explainable.

Nothing existing is rewritten: the older ``work_pattern`` tables keep working and a
one-day ``shift_override`` still has the highest priority.

Revision ID: 0006
Revises: 0005
Create Date: 2026-12-01 09:00:00
"""

from __future__ import annotations

from collections.abc import Sequence

import sqlalchemy as sa
from alembic import op

import chronicle.db.types

revision: str = "0006"
down_revision: str | None = "0005"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None

TIMESTAMPS = (
	sa.Column("created_at", sa.DateTime(timezone=True), server_default=sa.text("now()"), nullable=False),
	sa.Column("updated_at", sa.DateTime(timezone=True), server_default=sa.text("now()"), nullable=False),
)


def upgrade() -> None:
	op.create_table(
		"work_policy",
		sa.Column("name", sa.String(length=150), nullable=False),
		sa.Column("description", sa.Text(), nullable=True),
		sa.Column("active", sa.Boolean(), server_default=sa.true(), nullable=False),
		sa.Column("id", sa.BigInteger(), sa.Identity(always=True), nullable=False),
		*TIMESTAMPS,
		sa.PrimaryKeyConstraint("id", name=op.f("pk_work_policy")),
		sa.UniqueConstraint("name", name=op.f("uq_work_policy_name")),
	)

	op.create_table(
		"work_policy_version",
		sa.Column("work_policy_id", sa.BigInteger(), nullable=False),
		sa.Column("version_no", sa.Integer(), nullable=False),
		sa.Column("effective_from", chronicle.db.types.JDate(), nullable=False),
		sa.Column("effective_to", chronicle.db.types.JDate(), nullable=True),
		sa.Column("weekly_rest_day", sa.SmallInteger(), nullable=True),
		sa.Column("status", sa.String(length=20), server_default="draft", nullable=False),
		sa.Column("note", sa.Text(), nullable=True),
		sa.Column("id", sa.BigInteger(), sa.Identity(always=True), nullable=False),
		*TIMESTAMPS,
		sa.CheckConstraint("status IN ('draft', 'active', 'archived')", name=op.f("ck_work_policy_version_status_valid")),
		sa.CheckConstraint(
			"effective_to IS NULL OR effective_to >= effective_from", name=op.f("ck_work_policy_version_effective_range")
		),
		sa.CheckConstraint(
			"weekly_rest_day BETWEEN 0 AND 6", name=op.f("ck_work_policy_version_weekly_rest_day_range")
		),
		sa.ForeignKeyConstraint(
			["work_policy_id"],
			["work_policy.id"],
			name=op.f("fk_work_policy_version_work_policy_id_work_policy"),
			ondelete="CASCADE",
		),
		sa.PrimaryKeyConstraint("id", name=op.f("pk_work_policy_version")),
		sa.UniqueConstraint(
			"work_policy_id", "version_no", name=op.f("uq_work_policy_version_work_policy_id_version_no")
		),
	)
	op.create_index(
		op.f("ix_work_policy_version_work_policy_id"), "work_policy_version", ["work_policy_id"], unique=False
	)
	op.create_index(op.f("ix_work_policy_version_status"), "work_policy_version", ["status"], unique=False)

	op.create_table(
		"work_policy_day",
		sa.Column("work_policy_version_id", sa.BigInteger(), nullable=False),
		sa.Column("weekday", sa.SmallInteger(), nullable=False),
		sa.Column("shift_id", sa.BigInteger(), nullable=True),
		sa.Column("id", sa.BigInteger(), sa.Identity(always=True), nullable=False),
		sa.CheckConstraint("weekday BETWEEN 0 AND 6", name=op.f("ck_work_policy_day_weekday_range")),
		sa.ForeignKeyConstraint(
			["shift_id"],
			["shift.id"],
			name=op.f("fk_work_policy_day_shift_id_shift"),
		),
		sa.ForeignKeyConstraint(
			["work_policy_version_id"],
			["work_policy_version.id"],
			name=op.f("fk_work_policy_day_work_policy_version_id_work_policy_version"),
			ondelete="CASCADE",
		),
		sa.PrimaryKeyConstraint("id", name=op.f("pk_work_policy_day")),
		sa.UniqueConstraint(
			"work_policy_version_id", "weekday", name=op.f("uq_work_policy_day_work_policy_version_id_weekday")
		),
	)
	op.create_index(
		op.f("ix_work_policy_day_work_policy_version_id"),
		"work_policy_day",
		["work_policy_version_id"],
		unique=False,
	)

	op.create_table(
		"work_policy_assignment",
		sa.Column("target_type", sa.String(length=20), nullable=False),
		sa.Column("employee_id", sa.BigInteger(), nullable=True),
		sa.Column("designation_id", sa.BigInteger(), nullable=True),
		sa.Column("department_id", sa.BigInteger(), nullable=True),
		sa.Column("work_policy_version_id", sa.BigInteger(), nullable=False),
		sa.Column("valid_from", chronicle.db.types.JDate(), nullable=False),
		sa.Column("valid_to", chronicle.db.types.JDate(), nullable=True),
		sa.Column("note", sa.Text(), nullable=True),
		sa.Column("id", sa.BigInteger(), sa.Identity(always=True), nullable=False),
		*TIMESTAMPS,
		sa.CheckConstraint(
			"target_type IN ('employee', 'designation', 'department', 'company')",
			name=op.f("ck_work_policy_assignment_target_type_valid"),
		),
		sa.CheckConstraint(
			"(target_type = 'employee') = (employee_id IS NOT NULL) "
			"AND (target_type = 'designation') = (designation_id IS NOT NULL) "
			"AND (target_type = 'department') = (department_id IS NOT NULL)",
			name=op.f("ck_work_policy_assignment_target_matches_type"),
		),
		sa.CheckConstraint(
			"valid_to IS NULL OR valid_to >= valid_from", name=op.f("ck_work_policy_assignment_valid_range")
		),
		sa.ForeignKeyConstraint(
			["department_id"],
			["department.id"],
			name=op.f("fk_work_policy_assignment_department_id_department"),
			ondelete="CASCADE",
		),
		sa.ForeignKeyConstraint(
			["designation_id"],
			["designation.id"],
			name=op.f("fk_work_policy_assignment_designation_id_designation"),
			ondelete="CASCADE",
		),
		sa.ForeignKeyConstraint(
			["employee_id"],
			["employee.id"],
			name=op.f("fk_work_policy_assignment_employee_id_employee"),
			ondelete="CASCADE",
		),
		sa.ForeignKeyConstraint(
			["work_policy_version_id"],
			["work_policy_version.id"],
			name="fk_work_policy_assignment_version",
		),
		sa.PrimaryKeyConstraint("id", name=op.f("pk_work_policy_assignment")),
	)
	for column in ("employee_id", "designation_id", "department_id", "work_policy_version_id"):
		op.create_index(
			op.f(f"ix_work_policy_assignment_{column}"), "work_policy_assignment", [column], unique=False
		)

	# Provenance on the calculated day: which version supplied the shift.
	op.add_column("daily_attendance", sa.Column("policy_version_id", sa.BigInteger(), nullable=True))
	op.create_foreign_key(
		op.f("fk_daily_attendance_policy_version_id_work_policy_version"),
		"daily_attendance",
		"work_policy_version",
		["policy_version_id"],
		["id"],
	)
	op.create_index(
		op.f("ix_daily_attendance_policy_version_id"),
		"daily_attendance",
		["policy_version_id"],
		unique=False,
	)


def downgrade() -> None:
	op.drop_index(op.f("ix_daily_attendance_policy_version_id"), table_name="daily_attendance")
	op.drop_constraint(
		op.f("fk_daily_attendance_policy_version_id_work_policy_version"), "daily_attendance", type_="foreignkey"
	)
	op.drop_column("daily_attendance", "policy_version_id")
	op.drop_table("work_policy_assignment")
	op.drop_table("work_policy_day")
	op.drop_table("work_policy_version")
	op.drop_table("work_policy")

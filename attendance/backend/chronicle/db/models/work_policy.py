"""Versioned working-time policies (clean-room addition, phase 1).

A ``WorkPolicy`` is a named schedule family (for example "کارکرد ۱۴۰۵"). Each
``WorkPolicyVersion`` is an immutable set of per-weekday rules with an effective date range:
changing working hours for a period (Ramadan, a one-day change, a temporary site schedule) adds
a version instead of editing the shift, so past calculations stay reproducible.

Resolution priority in ``services/policy.py``: a one-day ``ShiftOverride`` wins, then the
versioned policy, then the older ``WorkPattern``/``WorkPatternAssignment`` tables. Nothing in
the existing tables changes; this module only adds tables.
"""

from __future__ import annotations

from sqlalchemy import (
	BigInteger,
	Boolean,
	CheckConstraint,
	ForeignKey,
	Integer,
	SmallInteger,
	String,
	Text,
	UniqueConstraint,
	text,
)
from sqlalchemy.orm import Mapped, mapped_column, relationship

from chronicle.db.base import Base, IdMixin, TimestampMixin
from chronicle.db.types import JDate, enum_check

DRAFT, ACTIVE, ARCHIVED = "draft", "active", "archived"
POLICY_VERSION_STATUSES = (DRAFT, ACTIVE, ARCHIVED)

TARGET_EMPLOYEE, TARGET_DESIGNATION, TARGET_DEPARTMENT, TARGET_COMPANY = (
	"employee",
	"designation",
	"department",
	"company",
)
POLICY_ASSIGNMENT_TARGETS = (TARGET_EMPLOYEE, TARGET_DESIGNATION, TARGET_DEPARTMENT, TARGET_COMPANY)


class WorkPolicy(IdMixin, TimestampMixin, Base):
	__tablename__ = "work_policy"

	name: Mapped[str] = mapped_column(String(150), unique=True)
	description: Mapped[str | None] = mapped_column(Text)
	active: Mapped[bool] = mapped_column(Boolean, server_default=text("true"))

	versions: Mapped[list[WorkPolicyVersion]] = relationship(
		cascade="all, delete-orphan", order_by="WorkPolicyVersion.version_no"
	)


class WorkPolicyVersion(IdMixin, TimestampMixin, Base):
	__tablename__ = "work_policy_version"
	__table_args__ = (
		enum_check("status", POLICY_VERSION_STATUSES, name="status_valid"),
		CheckConstraint(
			"effective_to IS NULL OR effective_to >= effective_from", name="effective_range"
		),
		CheckConstraint("weekly_rest_day BETWEEN 0 AND 6", name="weekly_rest_day_range"),
		UniqueConstraint("work_policy_id", "version_no"),
	)

	work_policy_id: Mapped[int] = mapped_column(
		BigInteger, ForeignKey("work_policy.id", ondelete="CASCADE"), index=True
	)
	version_no: Mapped[int] = mapped_column(Integer)
	effective_from: Mapped[str] = mapped_column(JDate)
	effective_to: Mapped[str | None] = mapped_column(JDate)
	weekly_rest_day: Mapped[int | None] = mapped_column(SmallInteger)  # 0 = Saturday
	status: Mapped[str] = mapped_column(String(20), server_default=DRAFT, index=True)
	note: Mapped[str | None] = mapped_column(Text)

	policy: Mapped[WorkPolicy] = relationship(back_populates="versions")
	days: Mapped[list[WorkPolicyDay]] = relationship(
		cascade="all, delete-orphan", order_by="WorkPolicyDay.weekday"
	)


class WorkPolicyDay(IdMixin, Base):
	__tablename__ = "work_policy_day"
	__table_args__ = (
		CheckConstraint("weekday BETWEEN 0 AND 6", name="weekday_range"),
		UniqueConstraint("work_policy_version_id", "weekday"),
	)

	work_policy_version_id: Mapped[int] = mapped_column(
		BigInteger, ForeignKey("work_policy_version.id", ondelete="CASCADE"), index=True
	)
	weekday: Mapped[int] = mapped_column(SmallInteger)
	shift_id: Mapped[int | None] = mapped_column(BigInteger, ForeignKey("shift.id"))

	version: Mapped[WorkPolicyVersion] = relationship(back_populates="days")


class WorkPolicyAssignment(IdMixin, TimestampMixin, Base):
	"""A version given to one person, a designation, a department or the whole company."""

	__tablename__ = "work_policy_assignment"
	__table_args__ = (
		enum_check("target_type", POLICY_ASSIGNMENT_TARGETS, name="target_type_valid"),
		CheckConstraint(
			"(target_type = 'employee') = (employee_id IS NOT NULL) "
			"AND (target_type = 'designation') = (designation_id IS NOT NULL) "
			"AND (target_type = 'department') = (department_id IS NOT NULL)",
			name="target_matches_type",
		),
		CheckConstraint("valid_to IS NULL OR valid_to >= valid_from", name="valid_range"),
	)

	target_type: Mapped[str] = mapped_column(String(20))
	employee_id: Mapped[int | None] = mapped_column(
		BigInteger, ForeignKey("employee.id", ondelete="CASCADE"), index=True
	)
	designation_id: Mapped[int | None] = mapped_column(
		BigInteger, ForeignKey("designation.id", ondelete="CASCADE"), index=True
	)
	department_id: Mapped[int | None] = mapped_column(
		BigInteger, ForeignKey("department.id", ondelete="CASCADE"), index=True
	)
	work_policy_version_id: Mapped[int] = mapped_column(
		BigInteger, ForeignKey("work_policy_version.id", name="fk_work_policy_assignment_version"), index=True
	)
	valid_from: Mapped[str] = mapped_column(JDate)
	valid_to: Mapped[str | None] = mapped_column(JDate)
	note: Mapped[str | None] = mapped_column(Text)

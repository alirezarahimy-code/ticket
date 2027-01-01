"""virdi_csv: CSV exports of Virdi attendance software as a punch import format

The ZKTeco devices stay the primary source (they are polled first, adapter priority 0).
Virdi punches reach the same raw-punch table through a Punch Import Template with
``file_format = 'virdi_csv'``: the delimiter is sniffed and blank column specs are filled
from the Persian/English Virdi header aliases. No device log is ever cleared.

Revision ID: 0007
Revises: 0006
Create Date: 2026-12-02 09:00:00
"""

from __future__ import annotations

from collections.abc import Sequence

from alembic import op

revision: str = "0007"
down_revision: str | None = "0006"
branch_labels: str | Sequence[str] | None = None
depends_on: str | Sequence[str] | None = None


def upgrade() -> None:
	op.drop_constraint(
		op.f("ck_punch_import_template_file_format_valid"), "punch_import_template", type_="check"
	)
	op.create_check_constraint(
		op.f("ck_punch_import_template_file_format_valid"),
		"punch_import_template",
		"file_format IN ('csv', 'excel', 'zkteco_usb', 'virdi_csv')",
	)


def downgrade() -> None:
	op.drop_constraint(
		op.f("ck_punch_import_template_file_format_valid"), "punch_import_template", type_="check"
	)
	op.create_check_constraint(
		op.f("ck_punch_import_template_file_format_valid"),
		"punch_import_template",
		"file_format IN ('csv', 'excel', 'zkteco_usb')",
	)

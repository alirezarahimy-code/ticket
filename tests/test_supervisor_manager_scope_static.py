#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""نگهبان استاتیک دسترسی «سوپروایزری که مدیر چارت است» — تصمیم مالک ۲۰۲۶-۱۲-۰۴.

ریشهٔ اشکال: «سوپروایز» در تنظیمات ← کاربران یک نقش اعطایی است و نقش سیستمی را
عوض نمی‌کند. اعطای آن فقط `supervisor.panel` بود و دامنهٔ دیدن درخواست‌ها هم فقط از
روی نقش سیستمی ساخته می‌شد؛ پس مدیری که در چارت مدیر بود و در فهرست سوپروایزر هم
قرار داشت، صفحهٔ سوپروایزر را با «هیچ درخواستی» می‌دید.

اجرا: python3 tests/test_supervisor_manager_scope_static.py
"""

from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


def scope_body() -> str:
    source = read("lib/auth-scope.php")
    start = source.index("function ticket_scope(")
    end = source.index("function ticket_is_waiting_status(")
    return source[start:end]


def can_view_body() -> str:
    source = read("lib/auth-scope.php")
    start = source.index("function ticket_user_can_view(")
    end = source.index("function ticket_handler_level(")
    return source[start:end]


def test_supervisor_grant_now_covers_viewing_and_managing():
    permissions = read("permissions.php")
    start = permissions.index("function user_can_supervisor_grants()")
    block = permissions[start:permissions.index("}", start)]
    for code in (
        "supervisor.panel",
        "supervisor.decide",
        "supervisor.reopen",
        "queue.view",
        "ticket.edit",
        "ticket.view_all",
    ):
        assert f"'{code}'" in block, f"اعطای سوپروایز باید «{code}» را بدهد"
    # دسترسی‌های سنگین نباید از این مسیر بیایند.
    for heavy in ("settings.general", "settings.users", "logs.view", "food.groups_override"):
        assert heavy not in block, f"اعطای سوپروایز نباید «{heavy}» بدهد"


def test_granted_supervisor_is_global_in_scope_and_single_ticket_check():
    scope = scope_body()
    assert "user_is_key_role($user, 'supervisor')" in scope
    assert "&& user_can($user, 'ticket.view_all')" in scope
    assert "return ['', []];" in scope

    can_view = can_view_body()
    assert "user_is_key_role($user, 'supervisor')" in can_view
    assert "$permissionCheck($user, 'ticket.view_all')" in can_view


def test_manager_expert_scope_is_a_union_not_a_replacement():
    scope = scope_body()
    # دامنهٔ کارشناس برای مدیر، در شاخهٔ مدیر و به‌صورت OR با دامنهٔ چارت اضافه می‌شود.
    assert "$keyRoleGroups" in scope
    assert "service_group IN (" in scope
    assert "!in_array($role, ['support_manager', 'agent', 'manager'], true)" in scope

    can_view = can_view_body()
    # مدیر بدون درخت که کارشناس تعیین‌شده است، دیگر پیش از بررسی فهرست رد نمی‌شود.
    assert "$ticketGroup === 'it' ? 'it_expert' : 'support_expert'" in can_view


def test_supervisor_notifications_include_the_granted_list():
    functions = read("modules/request-center/lib/functions.php")
    assert "function request_center_supervisor_notify_ids(): array" in functions
    assert functions.count("request_center_supervisor_notify_ids()") >= 3
    assert "key_role_user_ids('supervisor')" in functions


if __name__ == "__main__":
    for name, fn in sorted(globals().items()):
        if name.startswith("test_") and callable(fn):
            fn()
            print(f"ok  {name}")
    print("supervisor-manager scope (r7): OK")

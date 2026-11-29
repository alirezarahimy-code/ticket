from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class LeftoverEmployeeListPermissionTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.reconciliation = (ROOT / "food-reconciliation.php").read_text(encoding="utf-8")
        cls.absent_report = (ROOT / "food-ticket.php").read_text(encoding="utf-8")

    def test_employee_list_allows_menu_view_or_menu_edit_but_no_unrelated_access(self):
        start = self.reconciliation.index("if ($method === 'GET' && $route === 'food-menu/reconciliation-employees')")
        end = self.reconciliation.index("\n    if (", start + 10)
        endpoint = self.reconciliation[start:end]
        self.assertIn("!food_order_user_can($user, 'food.menu')", endpoint)
        self.assertIn("!food_order_user_can($user, 'food.menu_edit')", endpoint)
        self.assertIn("food_order_user_can($user, 'food.menu') && !food_order_user_can($user, 'food.menu_edit')", endpoint)
        self.assertIn("WHERE company_id = ? AND is_active = 1", endpoint)
        self.assertNotIn("LIMIT 3000", endpoint)
        self.assertIn("$companyId", endpoint)
        self.assertNotIn("food_order_require_permission($user, 'food.menu');", endpoint)

    def test_global_route_gate_also_allows_menu_edit_before_module_dispatch(self):
        start = self.absent_report.index("function food_ticket_route_allowed")
        end = self.absent_report.index("\nfunction ", start + 10)
        route_gate = self.absent_report[start:end]
        self.assertIn("if ($route === 'food-menu/reconciliation-employees')", route_gate)
        self.assertIn("user_can($user, 'food.menu') || user_can($user, 'food.menu_edit')", route_gate)
        self.assertNotIn("'food-menu/reconciliation-employees'", route_gate[route_gate.index("$readMenu = ["):route_gate.index("$writeMenu = [")])

    def test_server_scoped_absence_report_survives_the_1_63_7_base(self):
        self.assertIn("function food_ticket_absent_lunch_scope", self.absent_report)
        self.assertIn("food_ticket_api_absent($from, $to, $rangeTotals, is_array($user) ? $user : [])", self.absent_report)
        self.assertIn("food_ticket_api_orders($fromDate, '', $toDate, $scopeUnitIds)", self.absent_report)


if __name__ == "__main__":
    unittest.main(verbosity=2)

from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class LeftoverEmployeeRouteCompatibilityTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.order = (ROOT / "food-order.php").read_text(encoding="utf-8")
        cls.ticket = (ROOT / "food-ticket.php").read_text(encoding="utf-8")

    def test_menu_dispatch_handles_the_exact_404_route_before_module_fallback(self):
        start = self.order.index("function food_order_menu_api_handle(")
        end = self.order.index("\nfunction ", start + 10)
        handler = self.order[start:end]
        route = "if ($method === 'GET' && $route === 'food-menu/reconciliation-employees')"
        self.assertIn(route, handler)
        self.assertLess(handler.index(route), handler.index("مسیر API برنامه غذایی پیدا نشد."))
        self.assertIn("!food_order_user_can($user, 'food.menu') && !food_order_user_can($user, 'food.menu_edit')", handler)
        self.assertIn("WHERE company_id = ? AND is_active = 1", handler)
        self.assertNotIn("LIMIT 3000", handler)
        self.assertIn("ORDER BY full_name, employee_number, id", handler)

    def test_expected_food_ticket_dispatch_and_route_gate_remain_present(self):
        self.assertIn("if ($page === 'food-ticket' && isset($_GET['food_api']))", (ROOT / "index.php").read_text(encoding="utf-8"))
        start = self.ticket.index("function food_ticket_api_handle(")
        end = self.ticket.index("\nfunction ", start + 10)
        handler = self.ticket[start:end]
        self.assertIn("if (str_starts_with($route, 'food-menu/'))", handler)
        start = self.ticket.index("if ($route === 'food-menu/reconciliation-employees')", self.ticket.index("function food_ticket_route_allowed"))
        self.assertIn("user_can($user, 'food.menu') || user_can($user, 'food.menu_edit')", self.ticket[start:start + 240])


if __name__ == "__main__":
    unittest.main(verbosity=2)

from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class LeftoverPeopleCompletenessTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.order = (ROOT / "food-order.php").read_text(encoding="utf-8")
        cls.reconciliation = (ROOT / "food-reconciliation.php").read_text(encoding="utf-8")
        cls.frontend = (ROOT / "assets/food-menu.js").read_text(encoding="utf-8")

    @staticmethod
    def route_block(source):
        start = source.index("if ($method === 'GET' && $route === 'food-menu/reconciliation-employees')")
        end = source.index("\n    if (", start + 10)
        return source[start:end]

    def test_both_dispatchers_fetch_all_active_company_users_without_role_or_limit_cutoffs(self):
        for source in (self.order, self.reconciliation):
            endpoint = self.route_block(source)
            self.assertIn("WHERE company_id = ? AND is_active = 1", endpoint)
            self.assertIn("ORDER BY full_name, employee_number, id", endpoint)
            self.assertNotIn("role IN", endpoint)
            self.assertNotIn("LIMIT 3000", endpoint)
            self.assertIn("$companyId", endpoint)
            self.assertIn("'employee_number'", endpoint)

    def test_selected_person_validation_matches_list_eligibility(self):
        self.assertIn("SELECT id FROM users WHERE id=? AND company_id=? AND is_active=1 LIMIT 1", self.reconciliation)
        self.assertNotIn("role IN ('user','local_user')", self.reconciliation)

    def test_duplicate_names_are_disambiguated_without_merging_accounts(self):
        self.assertIn("employeeNumber=String(person.employee_number||'').trim()", self.frontend)
        self.assertIn("کد پرسنلی ", self.frontend)
        self.assertIn("شناسه حساب ", self.frontend)
        self.assertIn("data-leftover-person-id", self.frontend)
        self.assertIn("identityLabel=employeeNumber?", self.frontend)
        self.assertIn("esc(identityLabel)", self.frontend)


if __name__ == "__main__":
    unittest.main(verbosity=2)

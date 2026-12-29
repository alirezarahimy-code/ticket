#!/usr/bin/env python3
"""Guards for the admin-only Agent transport settings and shared validation."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / 'modules/hardware-inventory'
TOOLS = ROOT / 'tools/hardware-inventory'
DOMAIN, PAGE, VIEWS = [(MODULE/p).read_text(encoding='utf-8') for p in ('DomainIntegration.php','Page.php','Views.php')]
PREFLIGHT, PREPARE = [(TOOLS/p).read_text(encoding='utf-8') for p in ('Test-InventoryReadiness.php','Prepare-Agent.php')]


class TransportSettings(unittest.TestCase):
    def test_form_matches_admin_action(self):
        settings = VIEWS.split('function hwi_view_settings(', 1)[1]
        self.assertIn('if ($canManage)', settings.split('Agent، HTTPS و گواهی', 1)[0])
        self.assertIn('enctype="multipart/form-data"', settings)
        self.assertIn('csrf_field()', settings)
        self.assertIn('name="hwi_action" value="save_agent_transport"', settings)
        action = PAGE.split("if ($hwiAction === 'save_agent_transport')",1)[1].split("if ($hwiAction === 'save_inbox_policy')",1)[0]
        for field in ('endpoint','agent_host','root_ca_file','agent_root_ca'):
            self.assertIn(f'name="{field}"', settings)
            self.assertIn(f"'{field}'", action)
        self.assertIn("require_permission('hardware_inventory.manage');", action)
        self.assertIn("require_csrf();\n        $hwiAction", PAGE.split("if ($hwiAction === 'save_agent_transport')",1)[0])
        self.assertLess(action.index('hwi_agent_root_ca_upload'), action.index('save_setting('))
        self.assertIn("hwi_audit_log($viewer, 'hardware_inventory_agent_transport_saved'", action)
        audit = action.split('hwi_audit_log(',1)[1].split(']);',1)[0]
        self.assertNotIn('$_POST', audit)
        self.assertNotIn('=> $der,', audit)
        self.assertIn("header('Location: hardware-inventory.php?view=settings', true, 303);", action)

    def test_shared_https_and_local_certificate_validation(self):
        for name in ('hwi_agent_endpoint_normalize','hwi_agent_endpoint_configured','hwi_agent_root_ca_path','hwi_agent_host_configured'):
            self.assertIn(f'function {name}(', DOMAIN)
        self.assertIn('hwi_agent_host_configured()', PAGE)
        self.assertIn('hwi_agent_root_ca_path()', PAGE)
        self.assertIn('hwi_agent_endpoint_normalize(', PREPARE)
        self.assertNotIn("save_setting('hwi_agent_endpoint'", PREPARE)
        for name in ('hwi_agent_host_configured','hwi_agent_root_ca_path','hwi_agent_endpoint_normalize'):
            self.assertIn(f"function_exists('{name}')", PREFLIGHT)
        self.assertEqual((DOMAIN + PAGE + VIEWS + PREPARE + PREFLIGHT).count("getenv('HWI_AGENT_ROOT_CA_PATH')"), 1)
        self.assertIn('is_uploaded_file($tmp)', DOMAIN)
        self.assertIn('openssl_x509_read($pem)', DOMAIN)
        self.assertIn('65536', DOMAIN)
        self.assertIn("'/api/hardware-inventory.php'", DOMAIN)

    def test_no_network_specific_defaults(self):
        example = 'https://inventory.example.local/ticket'
        self.assertIn(f'placeholder="{example}"', VIEWS)
        production = DOMAIN + PAGE + PREPARE + PREFLIGHT + VIEWS.replace(example, '').replace('inventory.example.local', '')
        self.assertNotRegex(production, r'(?i)https?://[a-z0-9-]+(?:\.[a-z0-9-]+)+')
        self.assertNotRegex(production, r'(?i)\b(?:[a-z0-9-]+\.)+(?:local|lan|internal|corp)\b')


if __name__ == '__main__':
    unittest.main(verbosity=2)

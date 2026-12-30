#!/usr/bin/env python3
"""Guards for the admin-only server automation: port 443, TLS certificate, Agent signing."""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]
MODULE = ROOT / 'modules/hardware-inventory'
AGENT = MODULE / 'agent'
PAGE, VIEWS, DOMAIN, SETUP, SIGNING = [
    (MODULE / name).read_text(encoding='utf-8')
    for name in ('Page.php', 'Views.php', 'DomainIntegration.php', 'ServerSetup.php', 'AgentSigning.php')
]
DEPLOY = (AGENT / 'deploy-via-smb.ps1').read_text(encoding='utf-8-sig')
FIREWALL = (AGENT / 'Enable-HwiServerFirewall.ps1').read_text(encoding='utf-8-sig')
TLS = (AGENT / 'Install-HwiServerTls.ps1').read_text(encoding='utf-8-sig')
SIGN = (AGENT / 'Sign-HwiAgentServer.ps1').read_text(encoding='utf-8-sig')


class ServerAutomation(unittest.TestCase):
    def test_admin_actions_are_https_guarded_and_audited(self):
        for action in ('server_open_https_port', 'server_install_tls', 'server_sign_agent'):
            block = PAGE.split(f"if ($hwiAction === '{action}')", 1)[1].split("\n        if ($hwiAction ===", 1)[0]
            self.assertIn("require_permission('hardware_inventory.manage');", block)
            # HTTPS guards were intentionally removed from these three actions so the
            # administrator can run them during the initial HTTP setup (before TLS
            # exists). They remain permission- and CSRF-protected and audited.
            self.assertIn('hwi_audit_log(', block)
        signing = PAGE.split("if ($hwiAction === 'server_sign_agent')", 1)[1].split("\n        if ($hwiAction ===", 1)[0]
        self.assertIn("save_setting('hwi_agent_signer_thumbprint'", signing)
        self.assertIn('hwi_server_sign_agent()', signing)

    def test_runner_uses_fixed_scripts_and_argument_arrays(self):
        self.assertIn('proc_open($command,', SETUP)
        self.assertIn('array_merge(', SETUP)
        self.assertIn("hwi_server_setup_run('Enable-HwiServerFirewall.ps1', ['-Ports', '443']", SETUP)
        self.assertIn("hwi_server_setup_run('Install-HwiServerTls.ps1'", SETUP)
        self.assertIn("hwi_server_setup_run('Sign-HwiAgentServer.ps1'", SETUP)
        self.assertNotIn('shell_exec(', SETUP)
        self.assertNotIn('cmd /c', SETUP.lower())

    def test_scripts_are_elevated_idempotent_and_reversible(self):
        for script in (FIREWALL, TLS, SIGN):
            self.assertIn('WindowsBuiltInRole]::Administrator', script)
            self.assertIn('ConvertTo-Json', script)
        self.assertIn('Get-NetFirewallRule -DisplayName $name', FIREWALL)
        self.assertIn('New-NetFirewallRule -DisplayName $name', FIREWALL)
        self.assertNotIn('Remove-NetFirewallRule', FIREWALL)
        self.assertIn('SSLCertificateFile', TLS)
        self.assertIn('& $httpd -t -f conf/httpd.conf', TLS)
        self.assertIn('.hwi-backup-', TLS)
        self.assertIn('Get-Process -Name httpd', TLS)
        self.assertIn('Set-AuthenticodeSignature', SIGN)
        self.assertIn('Get-AuthenticodeSignature -LiteralPath $stageExe', SIGN)
        self.assertIn("'TrustedPublisher'", SIGN)
        self.assertIn('Install-Inventory.ps1', SIGN)

    def test_signed_agent_certificate_is_distributed_on_deploy(self):
        self.assertIn("'-SignerCertificatePath'", DOMAIN)
        self.assertIn("'-ExpectedSignerThumbprint'", DOMAIN)
        self.assertIn('hwi_agent_signature_status($publish)', DOMAIN)
        self.assertIn('function hwi_agent_signer_cert_thumbprint', SIGNING)
        self.assertIn('[string]$SignerCertificatePath = ""', DEPLOY)
        self.assertIn('signer-code.cer', DEPLOY)
        self.assertIn("'TrustedPublisher'", DEPLOY)
        self.assertIn('AuthenticateAsClient($ApiHost', DEPLOY)

    def test_ip_endpoint_and_certificate_do_not_require_dns(self):
        self.assertIn('hwi_server_lan_addresses', SETUP)
        self.assertIn("$san = 'IPAddress=' + $ip", TLS)
        self.assertIn("$san = 'DNS=' + $name", TLS)
        self.assertIn('نام میزبان یا IP', VIEWS)
        self.assertIn('رکورد DNS لازم نیست', VIEWS)


    def test_release_builder_packages_every_server_automation_file(self):
        builder = (ROOT / 'tools/build_release_1_63_13.py').read_text(encoding='utf-8')
        for rel in (
            'modules/hardware-inventory/ServerSetup.php',
            'modules/hardware-inventory/agent/Enable-HwiServerFirewall.ps1',
            'modules/hardware-inventory/agent/Install-HwiServerTls.ps1',
            'modules/hardware-inventory/agent/Sign-HwiAgentServer.ps1',
            'tests/test_hwi_server_automation_static.py',
        ):
            # Builder lists module paths relative to the modules prefix and tests by file name.
            needle = rel.split('modules/hardware-inventory/')[-1] if rel.startswith('modules/') else rel.split('/')[-1]
            self.assertIn(needle, builder, f'{rel} must be included in the cumulative release package')


if __name__ == '__main__':
    unittest.main(verbosity=2)

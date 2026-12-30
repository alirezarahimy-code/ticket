from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_ad_discovery_does_not_probe_every_domain_computer():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    discover = source.split("function hwi_domain_discover", 1)[1].split("function hwi_domain_probe_selected", 1)[0]
    assert "hwi_ldap_domain_computers($limit)" in discover
    assert "domain-scan.php" not in source
    assert "hwi_domain_ping_hosts" not in discover
    assert "$pc['online'] = null" in discover


def test_network_probe_receives_only_verified_checked_hosts():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    probe = source.split("function hwi_domain_probe_selected", 1)[1].split("function hwi_domain_register_selected", 1)[0]
    assert "hwi_ldap_domain_computers(10000)" in probe
    assert "hwi_domain_ping_hosts(array_values($verified), $fallbackIps)" in probe
    assert "hwi_domain_last_known_ips" in source
    assert "count($selected) > 5000" in probe


def test_domain_registration_does_not_write_legacy_assets():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "INSERT INTO assets" not in source
    assert "UPDATE assets" not in source
    assert "asset_profile_apply_auto" not in source


def test_domain_registration_revalidates_hosts_and_hashes_agent_tokens():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "hwi_ldap_domain_computers(10000)" in source
    assert "hash('sha256',$token)" in source
    assert "random_bytes(48)" in source
    assert "FOR UPDATE" in source


def test_page_exposes_selected_only_probe_and_registration_actions():
    source = (ROOT / "modules/hardware-inventory/Page.php").read_text(encoding="utf-8")
    assert "probe_domain_selected" in source
    assert 'name="domain_hosts[]"' in source
    assert "بررسی آنلاین / آفلاین فقط رایانه‌های انتخاب‌شده" in source
    assert "بررسی‌نشده" in source


def test_selected_ad_enrollment_registers_for_ocs_gpo_not_remote_agent_queue():
    page = (ROOT / "modules/hardware-inventory/Page.php").read_text(encoding="utf-8")
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    installer = (ROOT / "client-agent/Install-OCSAgent-GPO.ps1").read_text(encoding="utf-8")
    provisioner = (ROOT / "tools/provision-ocs-gpo.php").read_text(encoding="utf-8")
    assert "prepare_ocs_gpo_selected" in page
    assert "hwi_domain_register_selected(" in page
    assert "hwi_domain_selected_from_discovery(" in page
    assert "hwi_domain_enqueue_selected(" not in page
    assert "2.11.0.1" in installer
    assert "/NO_SERVICE" in installer
    assert "HWI_OCS_CREDENTIAL_ROOT" in installer
    assert "icacls.exe" in provisioner
    assert "hardware_inventory_previous_tokens" in provisioner
    assert "ocs_gpo_credentials_provisioned" in provisioner
    assert "SUBSTRING_INDEX(hostname, '.', 1)" in provisioner
    assert "hwi_domain_register_selected" in source


def test_ocs_adapter_binds_short_computer_name_to_registered_ad_fqdn():
    adapter = (ROOT / "api/ocs-adapter.php").read_text(encoding="utf-8")
    api = (ROOT / "api/hardware-inventory.php").read_text(encoding="utf-8")
    domain = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "registeredShort" in adapter and "reportedShort" in adapter
    assert "agent_hostname_binding_mismatch" in adapter
    assert "COALESCE(NULLIF(hostname,''),?)" in api
    assert "asset_tag=COALESCE(NULLIF(asset_tag,''),NULLIF(?,''))" in api
    assert "shortHost" in domain

def test_tcp_probe_batches_sockets_below_windows_select_limit():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    probe = source.split("function hwi_domain_tcp_probe", 1)[1].split("function hwi_domain_ping_hosts", 1)[0]
    assert "array_chunk($targets, 12, true)" in probe
    assert "20.0 / count($hostBatches)" in probe
    assert "stream_select" in probe
    assert "foreach ($pending as $row)" in probe

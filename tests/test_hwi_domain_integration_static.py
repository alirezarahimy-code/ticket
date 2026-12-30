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
    # سقف انتخاب ۵۰۰۰ رایانه است، پس فهرست تازه‌سازی‌شدهٔ AD باید بزرگ‌تر خوانده
    # شود تا همهٔ انتخاب‌شده‌ها دوباره تأیید شوند.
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
    assert "بررسی آنلاین‌بودن انتخاب‌شده‌ها" in source
    assert "بررسی‌نشده" in source


def test_selected_deployment_is_module_owned_and_uses_secure_powershell_remoting():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    page = (ROOT / "modules/hardware-inventory/Page.php").read_text(encoding="utf-8")
    deploy = (ROOT / "modules/hardware-inventory/agent/deploy-via-smb.ps1").read_text(encoding="utf-8")
    assert "deploy_domain_selected" in page
    assert "hwi_domain_probe_selected($selectedHosts)" in source
    assert "New-PSSession -ComputerName $ComputerName -Credential $credential" in deploy
    assert "Invoke-Command -Session $session" in deploy
    assert "[Security.SecureString]$TokenSecureString" in deploy
    assert "schtasks.exe" not in deploy

    assert "enrollment.token" not in deploy

def test_tcp_probe_batches_sockets_below_windows_select_limit():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    probe = source.split("function hwi_domain_tcp_probe", 1)[1].split("function hwi_domain_ping_hosts", 1)[0]
    assert "array_chunk($targets, 12, true)" in probe
    assert "20.0 / count($hostBatches)" in probe
    assert "stream_select" in probe
    assert "foreach ($pending as $row)" in probe

def test_ocs_replaces_only_the_legacy_collector_and_keeps_ticket_agent_credentials():
    page = (ROOT / "modules/hardware-inventory/Page.php").read_text(encoding="utf-8")
    provisioner = (ROOT / "tools/provision-ocs-gpo.php").read_text(encoding="utf-8")
    api = (ROOT / "api/hardware-inventory.php").read_text(encoding="utf-8")
    adapter = (ROOT / "api/ocs-adapter.php").read_text(encoding="utf-8")
    start = page.index("if ($hwiAction === 'prepare_ocs_gpo_selected')")
    end = page.index("if ($hwiAction === 'probe_agents')", start)
    ocs_action = page[start:end]
    assert "hwi_domain_register_selected($selectedHosts, $viewer, false)" in ocs_action
    assert "hwi_domain_deploy_selected" not in ocs_action
    assert "hwi_domain_enqueue_selected" not in ocs_action
    assert "OCS / جایگزینی Collector قدیمی" in page
    assert "Agent اختصاصی Ticket — Windows x64" in page
    assert "hardware_inventory_ocs_credentials" in provisioner
    assert "hardware_inventory_ocs_previous_tokens" in provisioner
    assert "UPDATE hardware_inventory_agents SET token_hash" not in provisioner
    assert "hardware_inventory_ocs_credentials" in adapter
    assert "hardware_inventory_ocs_previous_tokens" in adapter
    assert "hardware_inventory_ocs_credentials" in api


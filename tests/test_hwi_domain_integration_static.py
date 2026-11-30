from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def test_hardware_inventory_uses_existing_ad_and_reachability_services():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "ldap_domain_computers($limit)" in source
    assert "domain_scan_ping_hosts($hosts)" in source
    assert "hardware_inventory_agents" in source
    assert "hardware_inventory_events" in source


def test_domain_registration_does_not_write_legacy_assets():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "INSERT INTO assets" not in source
    assert "UPDATE assets" not in source
    assert "asset_profile_apply_auto" not in source


def test_domain_registration_revalidates_hosts_and_hashes_agent_tokens():
    source = (ROOT / "modules/hardware-inventory/DomainIntegration.php").read_text(encoding="utf-8")
    assert "ldap_domain_computers(2000)" in source
    assert "hash('sha256',$token)" in source
    assert "random_bytes(48)" in source
    assert "FOR UPDATE" in source

[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$Database,
    [Parameter(Mandatory=$true)][string]$DefaultsFile,
    [string]$MysqlPath = "mysql",
    [string]$MigrationPath = (Join-Path $PSScriptRoot "..\..\migrations\043-fleet-core.sql"),
    [string]$ReportPath = (Join-Path $PWD "fleet-migration-test-report.json"),
    [ValidateRange(10, 3600)][int]$CommandTimeoutSeconds = 180
)

$ErrorActionPreference = "Stop"
$expectedTables = 32
$expectedForeignKeys = 85
$expectedCollation = "utf8mb4_unicode_ci"
$expectedForeignKeyNames = @(
    "fk_fleet_approval_decider",
    "fk_fleet_assignment_approver",
    "fk_fleet_assignment_creator",
    "fk_fleet_assignment_driver",
    "fk_fleet_assignment_driver_res",
    "fk_fleet_assignment_leg",
    "fk_fleet_assignment_vehicle",
    "fk_fleet_assignment_vehicle_res",
    "fk_fleet_audit_actor",
    "fk_fleet_candidate_decider",
    "fk_fleet_candidate_driver",
    "fk_fleet_candidate_mission",
    "fk_fleet_candidate_vehicle",
    "fk_fleet_destination_creator",
    "fk_fleet_destination_exception_approver",
    "fk_fleet_destination_exception_creator",
    "fk_fleet_destination_exception_destination",
    "fk_fleet_destination_exception_driver",
    "fk_fleet_destination_exception_mission",
    "fk_fleet_driver_destination_destination",
    "fk_fleet_driver_destination_driver",
    "fk_fleet_driver_destination_grantor",
    "fk_fleet_driver_reservation_creator",
    "fk_fleet_driver_reservation_driver",
    "fk_fleet_driver_status_actor",
    "fk_fleet_driver_status_driver",
    "fk_fleet_drivers_creator",
    "fk_fleet_drivers_user",
    "fk_fleet_drivers_vehicle",
    "fk_fleet_dvh_approver",
    "fk_fleet_dvh_creator",
    "fk_fleet_dvh_driver",
    "fk_fleet_dvh_vehicle",
    "fk_fleet_exec_event_actor",
    "fk_fleet_exec_event_run",
    "fk_fleet_exec_event_stop",
    "fk_fleet_exec_member_creator",
    "fk_fleet_exec_member_service",
    "fk_fleet_exec_member_user",
    "fk_fleet_exec_run_creator",
    "fk_fleet_exec_run_driver",
    "fk_fleet_exec_run_driver_res",
    "fk_fleet_exec_run_service",
    "fk_fleet_exec_run_vehicle",
    "fk_fleet_exec_run_vehicle_res",
    "fk_fleet_exec_service_creator",
    "fk_fleet_exec_stop_member",
    "fk_fleet_exec_stop_service",
    "fk_fleet_itinerary_dropoff_leg",
    "fk_fleet_itinerary_leg_mission",
    "fk_fleet_itinerary_mission_request",
    "fk_fleet_itinerary_passenger_request",
    "fk_fleet_itinerary_pickup_leg",
    "fk_fleet_mission_leg_mission",
    "fk_fleet_mission_request_mission",
    "fk_fleet_mission_request_request",
    "fk_fleet_mission_stop_leg",
    "fk_fleet_missions_creator",
    "fk_fleet_passenger_dropoff",
    "fk_fleet_passenger_pickup",
    "fk_fleet_passenger_request",
    "fk_fleet_passenger_user",
    "fk_fleet_presence_driver",
    "fk_fleet_presence_reporter",
    "fk_fleet_priority_creator",
    "fk_fleet_request_events_actor",
    "fk_fleet_request_events_request",
    "fk_fleet_request_stop_request",
    "fk_fleet_requests_org",
    "fk_fleet_requests_requester",
    "fk_fleet_settings_actor",
    "fk_fleet_transfer_approver",
    "fk_fleet_transfer_creator",
    "fk_fleet_transfer_from_assignment",
    "fk_fleet_transfer_from_itinerary_leg",
    "fk_fleet_transfer_from_itinerary_passenger",
    "fk_fleet_transfer_passenger",
    "fk_fleet_transfer_to_assignment",
    "fk_fleet_transfer_to_itinerary_leg",
    "fk_fleet_transfer_to_itinerary_passenger",
    "fk_fleet_vehicle_reservation_creator",
    "fk_fleet_vehicle_reservation_vehicle",
    "fk_fleet_vehicles_creator",
    "fk_fleet_vsh_actor",
    "fk_fleet_vsh_vehicle"
)
$expectedTableNames = @(
    "fleet_approvals", "fleet_assignment_candidates", "fleet_assignments", "fleet_audit_logs",
    "fleet_destination_exceptions", "fleet_destinations", "fleet_driver_destination_permissions",
    "fleet_driver_presence", "fleet_driver_reservations", "fleet_driver_status_events",
    "fleet_driver_vehicle_history", "fleet_drivers", "fleet_executive_run_events",
    "fleet_executive_service_members", "fleet_executive_service_runs", "fleet_executive_service_stops",
    "fleet_executive_services", "fleet_mission_legs", "fleet_mission_requests", "fleet_mission_stops",
    "fleet_missions", "fleet_passenger_itinerary", "fleet_passenger_transfers", "fleet_priority_rules",
    "fleet_request_events", "fleet_request_passengers", "fleet_request_stops", "fleet_requests",
    "fleet_settings", "fleet_vehicle_reservations", "fleet_vehicle_status_history", "fleet_vehicles"
)

function Invoke-MySql {
    param([string[]]$Arguments, [string]$InputText = "")
    $psi = [System.Diagnostics.ProcessStartInfo]::new()
    $psi.FileName = $MysqlPath
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.RedirectStandardInput = $true
    $psi.CreateNoWindow = $true
    foreach ($arg in $Arguments) { [void]$psi.ArgumentList.Add($arg) }
    $process = [System.Diagnostics.Process]::new()
    $process.StartInfo = $psi
    try {
        if (-not $process.Start()) { throw "Could not start mysql client." }
        $stdoutTask = $process.StandardOutput.ReadToEndAsync()
        $stderrTask = $process.StandardError.ReadToEndAsync()
        $process.StandardInput.Write($InputText)
        $process.StandardInput.Close()
        if (-not $process.WaitForExit($CommandTimeoutSeconds * 1000)) {
            try { $process.Kill() } catch {}
            [void]$process.WaitForExit(5000)
            throw "MySQL client timed out after $CommandTimeoutSeconds seconds."
        }
        $process.WaitForExit()
        $stdout = $stdoutTask.GetAwaiter().GetResult()
        $stderr = $stderrTask.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0) {
            throw "MySQL client failed (exit $($process.ExitCode)): $stderr"
        }
        return $stdout.Trim()
    }
    finally {
        $process.Dispose()
    }
}
function Invoke-Query([string]$Sql) {
    return Invoke-MySql -Arguments @(
        "--defaults-extra-file=$DefaultsFile",
        "--batch", "--skip-column-names", "--raw",
        "--database=$Database", "--execute=$Sql"
    )
}

function Invoke-Migration([string]$Sql) {
    [void](Invoke-MySql -Arguments @(
        "--defaults-extra-file=$DefaultsFile",
        "--default-character-set=utf8mb4",
        "--database=$Database"
    ) -InputText $Sql)
}

try {
    if ($Database -notmatch '(^|_)fleet_test$') {
        throw "Safety stop: database name must end exactly with '_fleet_test'. No SQL was executed."
    }
    if (-not (Test-Path -LiteralPath $DefaultsFile -PathType Leaf)) {
        throw "MySQL defaults file not found. Use a protected client option file; do not put passwords in command arguments."
    }
    if (-not (Test-Path -LiteralPath $MigrationPath -PathType Leaf)) {
        throw "Migration file not found: $MigrationPath"
    }

    $version = Invoke-Query "SELECT VERSION();"
    if ($version -match 'MariaDB') {
        $versionMatch = [regex]::Match($version, '(\d+\.\d+\.\d+)-MariaDB')
        if (-not $versionMatch.Success -or ([version]$versionMatch.Groups[1].Value -lt [version]'10.4.0')) {
            throw "Unsupported MariaDB version. Fleet migration requires MariaDB 10.4+; detected: $version"
        }
    } else {
        $versionMatch = [regex]::Match($version, '^(\d+\.\d+\.\d+)')
        if (-not $versionMatch.Success -or ([version]$versionMatch.Groups[1].Value -lt [version]'5.7.0')) {
            throw "Unsupported MySQL version. Fleet migration requires MySQL 5.7+; detected: $version"
        }
    }
    $baseTables = Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name IN ('users','org_units','schema_updates');"
    if ($baseTables -ne "3") { throw "The target must be a pre-upgrade 1.63.12 clone containing users, org_units and schema_updates." }

    $baseline042 = Invoke-Query "SELECT COUNT(*) FROM schema_updates WHERE migration = '042-food-invoice-finalization-state.sql';"
    if ($baseline042 -ne "1") { throw "The target does not show the expected 1.63.12 migration baseline (042)." }
    $already043 = Invoke-Query "SELECT COUNT(*) FROM schema_updates WHERE migration = '043-fleet-core.sql';"
    if ($already043 -ne "0") { throw "Migration 043 is already recorded; use a clean pre-migration clone." }

    $existingFleet = Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_';"
    if ($existingFleet -ne "0") { throw "Safety stop: target already contains fleet_* tables. Use a clean pre-migration clone." }

    $sql = [System.IO.File]::ReadAllText((Resolve-Path -LiteralPath $MigrationPath), [System.Text.Encoding]::UTF8)
    if ([string]::IsNullOrWhiteSpace($sql)) { throw "Migration file is empty." }

    Invoke-Migration $sql
    $firstTables = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_';")
    $firstFks = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND LEFT(table_name, 6) = 'fleet_';")
    $firstInnoDb = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' AND engine = 'InnoDB';")
    $firstCollation = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' AND table_collation = '$expectedCollation';")
    $firstActiveColumn = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fleet_mission_requests' AND column_name = 'active_request_id' AND GENERATION_EXPRESSION <> '';")
    $firstActiveIndex = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'fleet_mission_requests' AND index_name = 'uq_fleet_mission_request_active' AND non_unique = 0 AND column_name = 'active_request_id';")
    if ($firstTables -ne $expectedTables) { throw "First run created $firstTables fleet tables; expected $expectedTables." }
    if ($firstFks -ne $expectedForeignKeys) { throw "First run created $firstFks foreign keys; expected $expectedForeignKeys." }
    $firstFkNames = @((Invoke-Query "SELECT constraint_name FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND LEFT(table_name, 6) = 'fleet_' ORDER BY constraint_name;") -split "\r?\n")
    if (Compare-Object -ReferenceObject $expectedForeignKeyNames -DifferenceObject $firstFkNames) {
        throw "The created fleet foreign-key names do not match the approved 85-constraint DDL manifest."
    }
    if ($firstInnoDb -ne $expectedTables) { throw "Only $firstInnoDb of $expectedTables fleet tables use InnoDB." }
    if ($firstCollation -ne $expectedTables) { throw "Only $firstCollation of $expectedTables fleet tables use $expectedCollation." }
    if ($firstActiveColumn -ne 1 -or $firstActiveIndex -ne 1) {
        throw "The active-request generated column and unique index are missing or invalid."
    }

    $firstNames = @((Invoke-Query "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' ORDER BY table_name;") -split "\r?\n")
    if (Compare-Object -ReferenceObject $expectedTableNames -DifferenceObject $firstNames) {
        throw "The created fleet table names do not match the approved 32-table DDL specification."
    }
    Invoke-Migration $sql
    $secondTables = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_';")
    $secondFks = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND LEFT(table_name, 6) = 'fleet_';")
    $secondInnoDb = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' AND engine = 'InnoDB';")
    $secondCollation = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' AND table_collation = '$expectedCollation';")
    $secondActiveColumn = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fleet_mission_requests' AND column_name = 'active_request_id' AND GENERATION_EXPRESSION <> '';")
    $secondActiveIndex = [int](Invoke-Query "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'fleet_mission_requests' AND index_name = 'uq_fleet_mission_request_active' AND non_unique = 0 AND column_name = 'active_request_id';")
    $secondNames = @((Invoke-Query "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, 6) = 'fleet_' ORDER BY table_name;") -split "\r?\n")
    if ($secondTables -ne $expectedTables -or $secondFks -ne $expectedForeignKeys -or $secondInnoDb -ne $expectedTables -or $secondCollation -ne $expectedTables -or $secondActiveColumn -ne 1 -or $secondActiveIndex -ne 1) {
        throw "Rerun changed schema unexpectedly (tables=$secondTables, FKs=$secondFks, InnoDB=$secondInnoDb, collation=$secondCollation)."
    }
    if (Compare-Object -ReferenceObject $firstNames -DifferenceObject $secondNames) {
        throw "Fleet table names changed between first run and rerun."
    }
    $secondFkNames = @((Invoke-Query "SELECT constraint_name FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND LEFT(table_name, 6) = 'fleet_' ORDER BY constraint_name;") -split "\r?\n")
    if (Compare-Object -ReferenceObject $expectedForeignKeyNames -DifferenceObject $secondFkNames) {
        throw "Fleet foreign-key names changed or disappeared between first run and rerun."
    }

    $report = [ordered]@{
        result = "PASS"
        database = $Database
        server_version = $version
        migration = "043-fleet-core.sql"
        first_run_fleet_tables = $firstTables
        first_run_foreign_keys = $firstFks
        first_run_innodb_tables = $firstInnoDb
        first_run_expected_collation_tables = $firstCollation
        first_run_active_request_generated_column = $firstActiveColumn
        first_run_active_request_unique_index = $firstActiveIndex
        rerun_fleet_tables = $secondTables
        rerun_foreign_keys = $secondFks
        rerun_innodb_tables = $secondInnoDb
        rerun_expected_collation_tables = $secondCollation
        rerun_active_request_generated_column = $secondActiveColumn
        rerun_active_request_unique_index = $secondActiveIndex
        command_timeout_seconds = $CommandTimeoutSeconds
        checked_at_utc = [DateTime]::UtcNow.ToString("o")
        scope = "Migration execution and idempotent rerun only; not a full updater, fresh-install, rollback, or restore test."
    }
    $report | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $ReportPath -Encoding UTF8
    $report | ConvertTo-Json -Depth 5
    exit 0
}
catch {
    $report = [ordered]@{
        result = "FAIL"
        database = $Database
        migration = "043-fleet-core.sql"
        error = $_.Exception.Message
        checked_at_utc = [DateTime]::UtcNow.ToString("o")
        scope = "No automatic DROP/DELETE/restore is performed. Inspect the disposable clone and restore it from its snapshot before retrying."
    }
    $report | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $ReportPath -Encoding UTF8
    Write-Error $_
    exit 1
}

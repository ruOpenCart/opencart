# Run from the fork root, with Docker, PowerShell 7 and PHP CLI with Zip.
# Use only with the disposable stores created here on free ports 4404 and 4405.
param([ValidateSet('mysql:8.4.13','mariadb:11.8.10')][string]$Database = 'mariadb:11.8.10')
$ErrorActionPreference = 'Stop'
$project = 're4-sql-' + [guid]::NewGuid().ToString('N').Substring(0, 10)
$label = "label=com.docker.compose.project=$project"
$web = "$project-web-1"
$dir = "ocn/re/build/$project"
if ((Test-Path $dir) -or (docker ps -aq --filter $label)) { throw 'Project already exists' }
try {
    php -d extension=zip ocn/re/install-test.php ocn/re/dist/opencart-4.1.0.4.RE2-local.zip "--name=$project" --port=4404 --php=8.3.38 "--db=$Database" --install=all --keep
    if ($LASTEXITCODE) { throw 'Installation failed' }

    # Reuse perf3 without changing its safety guard or editing its source file.
    $fixture = (Get-Content -Raw ocn/re/tests/perf3.php).Replace('localhost:4398','localhost:4404')
    if ($Database.StartsWith('mysql:')) {
        $fixture = $fixture.Replace("if (!str_contains(`$db->server_info, 'MariaDB')) exit(2);",@'
if (!str_starts_with($db->server_info, '8.4.')) exit(2);
$db->query("SET SESSION cte_max_recursion_depth=10001");
$db->query("CREATE TEMPORARY TABLE seq_1_to_10000 AS WITH RECURSIVE n(seq) AS (SELECT 1 UNION ALL SELECT seq+1 FROM n WHERE seq<10000) SELECT seq FROM n");
'@)
    }
    $fixture | docker exec -i -e RE_PERF_TEST=1 $web php
    if ($LASTEXITCODE) { throw 'Fixture failed' }
    Copy-Item upload/catalog/model/catalog/product.php "$dir/upload/catalog/model/catalog/product.php"
    Get-Content -Raw ocn/re/tests/sql4.php | docker exec -i -e RE_SQL_TEST=1 $web php
    if ($LASTEXITCODE) { throw 'Result comparison failed' }
} finally {
    docker compose -p $project -f ocn/re/install-test/compose.yml down
    if ($LASTEXITCODE -or (docker ps -aq --filter $label) -or (docker network ls -q --filter $label)) { throw "Check cleanup of $project" }
}

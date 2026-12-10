param([Parameter(Mandatory=$true)][string]$MariaDbHome,[string]$Php='php')
$ErrorActionPreference='Stop'
$versionText=& "$MariaDbHome/bin/mariadbd.exe" --version
if($versionText -notmatch '([0-9]+\.[0-9]+\.[0-9]+)-MariaDB'){throw 'Cannot determine actual MariaDB binary version'}
$actualVersion=$Matches[1]
$startup=& "$PSScriptRoot/start-catalog.ps1" -MariaDbHome $MariaDbHome -Port (Get-Random -Minimum 26000 -Maximum 39000)
$line=$startup | Where-Object {$_ -like 'SCIENTIFIC_MARIADB_CONFIG=*'} | Select-Object -Last 1
if(!$line){throw 'Fresh isolated server configuration required'}
$env:SCIENTIFIC_MARIADB_CONFIG=$line.Substring('SCIENTIFIC_MARIADB_CONFIG='.Length)
$config=Get-Content -LiteralPath $env:SCIENTIFIC_MARIADB_CONFIG -Raw | ConvertFrom-Json
# The shared launcher has a historical version label. The actual binary/server
# must match; never report 10.11 compatibility from an 11.4 run.
$config.version=$actualVersion
[IO.File]::WriteAllText($env:SCIENTIFIC_MARIADB_CONFIG,($config|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
Write-Output "EVIDENCE_DIRECTORY=$($config.directory)"
try{
 $steps=@(@('catalog.php','init'),@('catalog.php','01_apply.sql'),@('academic-plans.php','fixture'),
  @('academic-plans.php','complete-runtime-fixture'),@('academic-plans.php','complete-decision-fixture'),
  @('shared-sports-plan.php','legacy-fixture'),@('academic-plans.php','01_apply.sql'),@('academic-plans.php','02_verify.sql'),
  @('catalog-completion.php','01_apply.sql'),@('elective-placement.php','install'),
  @('shared-sports-plan.php','prepare'),@('shared-sports-plan.php','run'))
 foreach($step in $steps){
  if($step[0] -eq 'shared-sports-plan.php'){
   & $Php -d memory_limit=2048M "$PSScriptRoot/$($step[0])" $step[1] $config.directory
  }else{
   & $Php -d memory_limit=2048M "$PSScriptRoot/$($step[0])" $step[1]
  }
  if($LASTEXITCODE -ne 0){throw "Synthetic check failed: $($step -join ' ')"}
 }
}finally{
 & $Php "$PSScriptRoot/catalog.php" shutdown
 if($LASTEXITCODE -ne 0){Write-Warning 'Verified disposable shutdown failed; no unrelated process was stopped.'}
 Remove-Item Env:SCIENTIFIC_MARIADB_CONFIG
}

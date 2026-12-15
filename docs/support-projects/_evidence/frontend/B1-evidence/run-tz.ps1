param(
  [Parameter(Mandatory = $true)][string[]]$Files,
  [string[]]$Zones = @('', 'America/Los_Angeles', 'Asia/Kolkata')
)
# Runs the given test files once per zone, with TZ set BEFORE node starts (PowerShell honours it; Git Bash does not reliably).
Set-Location C:\Users\MILAN\Downloads\g2gv0
foreach ($zone in $Zones) {
  if ($zone -eq '') { Remove-Item Env:TZ -ErrorAction SilentlyContinue; $label = '(machine zone)' } else { $env:TZ = $zone; $label = $zone }
  $offset = node -e "console.log(new Date(2026,11,8).getTimezoneOffset())"
  $out = node --import tsx --test @Files 2>&1
  $summary = $out | Select-String -Pattern '^# (tests|pass|fail|cancelled|skipped) '
  $line = ($summary | ForEach-Object { $_.Line.Trim() }) -join '  '
  Write-Output ("{0,-22} offset={1,-5} {2}" -f $label, $offset, $line)
  $failed = $out | Select-String -Pattern '^\s*not ok ' | Select-Object -First 8
  foreach ($f in $failed) { Write-Output ("    " + $f.Line.Trim()) }
}
Remove-Item Env:TZ -ErrorAction SilentlyContinue

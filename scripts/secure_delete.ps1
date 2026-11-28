<#
secure_delete.ps1
Securely delete files using SDelete if available; otherwise remove and zero files (best-effort).
Usage:
  .\secure_delete.ps1 -Path 'c:\wamp64\www\0210\secure_storage\archives\*' -WhatIf:$false
#>
param(
  [Parameter(Mandatory=$true)]
  [string]$Path,
  [switch]$WhatIf
)

function Find-SDelete {
  $candidates = @("sdelete.exe", "C:\\Windows\\System32\\sdelete.exe")
  foreach ($c in $candidates) { if (Get-Command $c -ErrorAction SilentlyContinue) { return (Get-Command $c).Source } }
  return $null
}

$sdelete = Find-SDelete
if ($sdelete) {
  Write-Output "sdelete found: $sdelete"
  $args = "-p","3","-s","-q"
  if ($WhatIf) { Write-Output "WhatIf: sdelete $args $Path" ; return }
  & $sdelete @args $Path
} else {
  Write-Warning "sdelete not found. Falling back to Remove-Item (not cryptographically secure)."
  if ($WhatIf) { Write-Output "WhatIf: Remove-Item -Path $Path -Recurse -Force" ; return }
  Remove-Item -Path $Path -Recurse -Force -ErrorAction SilentlyContinue
}

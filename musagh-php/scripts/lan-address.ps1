# Prints the laptop's Wi-Fi / Ethernet IPv4 address on the local network and the Windows network profile,
# as "address|profile" (e.g. "192.168.1.20|Private"). Used by start-app-lan.cmd. Prints nothing when not connected.
# Only the adapter that has a default gateway (the network the laptop really uses) is chosen; virtual adapters are skipped.
$config = Get-NetIPConfiguration |
    Where-Object { $_.IPv4DefaultGateway -ne $null -and $_.NetAdapter.Status -eq 'Up' -and $_.InterfaceDescription -notmatch 'Virtual|Hyper-V|VPN|TAP|Loopback' } |
    Select-Object -First 1
if ($config -eq $null) { exit 1 }
$address = ($config.IPv4Address | Select-Object -First 1).IPAddress
$profile = (Get-NetConnectionProfile -InterfaceIndex $config.InterfaceIndex -ErrorAction SilentlyContinue).NetworkCategory
Write-Output ($address + '|' + $profile)

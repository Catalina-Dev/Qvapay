param(
	[string]$PackageVersion
)

$ErrorActionPreference = 'Stop'

$pluginSlug = 'qvapay-woocommerce'
$pluginFile = Join-Path $PSScriptRoot 'qvapay-woocommerce.php'
$pluginContents = [System.IO.File]::ReadAllText($pluginFile)
$pluginVersionMatch = [regex]::Match($pluginContents, '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$')
if (-not $pluginVersionMatch.Success) {
	throw 'Could not read the plugin header version.'
}

$pluginVersion = $pluginVersionMatch.Groups[1].Value
if ([string]::IsNullOrWhiteSpace($PackageVersion)) {
	$PackageVersion = $pluginVersion
}

if ($PackageVersion -notmatch '^\d+\.\d+\.\d+$' -or $PackageVersion -cne $pluginVersion) {
	throw "Package version '$PackageVersion' must match the plugin header version '$pluginVersion'."
}

$version = $PackageVersion
$outputDirectory = Join-Path $PSScriptRoot 'dist'
$stagingDirectory = Join-Path $outputDirectory $pluginSlug
$archivePath = Join-Path $outputDirectory "$pluginSlug-$version.zip"
$rootArchivePath = Join-Path $PSScriptRoot "$pluginSlug-$version.zip"

if (Test-Path $stagingDirectory) {
	Remove-Item -Path $stagingDirectory -Recurse -Force
}
New-Item -ItemType Directory -Path $stagingDirectory -Force | Out-Null

$includedPaths = @(
	'qvapay-woocommerce.php',
	'uninstall.php',
	'readme.txt',
	'includes',
	'assets'
)

foreach ($relativePath in $includedPaths) {
	$source = Join-Path $PSScriptRoot $relativePath
	Copy-Item -Path $source -Destination $stagingDirectory -Recurse -Force
}

if (Test-Path $archivePath) {
	Remove-Item -Path $archivePath -Force
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$archive = [System.IO.Compression.ZipFile]::Open($archivePath, [System.IO.Compression.ZipArchiveMode]::Create)
try {
	$files = Get-ChildItem -Path $stagingDirectory -File -Recurse
	foreach ($file in $files) {
		$relativePath = $file.FullName.Substring($stagingDirectory.Length).TrimStart('\')
		$entryName = "$pluginSlug/$($relativePath.Replace('\', '/'))"
		[System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
			$archive,
			$file.FullName,
			$entryName,
			[System.IO.Compression.CompressionLevel]::Optimal
		) | Out-Null
	}
}
finally {
	$archive.Dispose()
	Remove-Item -Path $stagingDirectory -Recurse -Force
}

Write-Output "Plugin package created: $archivePath"
Copy-Item -LiteralPath $archivePath -Destination $rootArchivePath -Force
Write-Output "Installer copied to: $rootArchivePath"

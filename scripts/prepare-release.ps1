param(
	[Parameter(Mandatory = $true)]
	[string]$ProjectRoot,
	[switch]$ValidateExisting
)

$ErrorActionPreference = 'Stop'

$pluginSlug = 'qvapay-woocommerce'
$projectPath = (Resolve-Path -LiteralPath $ProjectRoot).Path
$pluginPath = Join-Path $projectPath 'qvapay-woocommerce.php'
$readmePath = Join-Path $projectPath 'readme.txt'
$buildPath = Join-Path $projectPath 'build.ps1'

foreach ($requiredPath in @($pluginPath, $readmePath, $buildPath)) {
	if (-not (Test-Path -LiteralPath $requiredPath -PathType Leaf)) {
		throw "Required release file '$requiredPath' was not found."
	}
}

$pluginContents = [System.IO.File]::ReadAllText($pluginPath)
$readmeContents = [System.IO.File]::ReadAllText($readmePath)
$headerPattern = '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$'
$constantPattern = "define\(\s*'QVAPAY_WC_VERSION',\s*'(\d+\.\d+\.\d+)'\s*\)"
$stableTagPattern = '(?m)^Stable tag:\s*(\d+\.\d+\.\d+)\s*$'
$headerMatches = [regex]::Matches($pluginContents, $headerPattern)
$constantMatches = [regex]::Matches($pluginContents, $constantPattern)
$stableTagMatches = [regex]::Matches($readmeContents, $stableTagPattern)

if ($headerMatches.Count -ne 1 -or $constantMatches.Count -ne 1 -or $stableTagMatches.Count -ne 1) {
	throw 'Expected exactly one plugin header version, version constant, and readme stable tag.'
}

$currentVersion = $headerMatches[0].Groups[1].Value
if ($constantMatches[0].Groups[1].Value -cne $currentVersion -or $stableTagMatches[0].Groups[1].Value -cne $currentVersion) {
	throw 'Plugin header, version constant, and readme stable tag must match before preparing a release.'
}

if ($ValidateExisting) {
	$nextVersion = $currentVersion
}
else {
	$versionParts = $currentVersion.Split('.')
	$major = [long]0
	$minor = [long]0
	$patch = [long]0
	if (
		-not [long]::TryParse($versionParts[0], [ref]$major) -or
		-not [long]::TryParse($versionParts[1], [ref]$minor) -or
		-not [long]::TryParse($versionParts[2], [ref]$patch) -or
		$patch -eq [long]::MaxValue
	) {
		throw "Plugin version '$currentVersion' cannot be incremented safely."
	}

	$nextVersion = '{0}.{1}.{2}' -f $major, $minor, ($patch + 1)
}

$rootArchivePath = Join-Path $projectPath "$pluginSlug-$nextVersion.zip"
if (-not $ValidateExisting -and (Test-Path -LiteralPath $rootArchivePath)) {
	throw "Installer '$rootArchivePath' already exists; refusing to overwrite an existing version."
}

if (-not $ValidateExisting) {
	$updatedPluginContents = $pluginContents
	foreach ($match in @($headerMatches[0], $constantMatches[0]) | Sort-Object Index -Descending) {
		$updatedMatch = $match.Value.Replace($currentVersion, $nextVersion)
		$updatedPluginContents = $updatedPluginContents.Substring(0, $match.Index) +
			$updatedMatch +
			$updatedPluginContents.Substring($match.Index + $match.Length)
	}
	$updatedReadmeContents = $readmeContents.Substring(0, $stableTagMatches[0].Index) +
		$stableTagMatches[0].Value.Replace($currentVersion, $nextVersion) +
		$readmeContents.Substring($stableTagMatches[0].Index + $stableTagMatches[0].Length)
	$utf8WithoutBom = New-Object System.Text.UTF8Encoding($false)

	[System.IO.File]::WriteAllText($pluginPath, $updatedPluginContents, $utf8WithoutBom)
	[System.IO.File]::WriteAllText($readmePath, $updatedReadmeContents, $utf8WithoutBom)

	& $buildPath -PackageVersion $nextVersion
	$distArchivePath = Join-Path (Join-Path $projectPath 'dist') "$pluginSlug-$nextVersion.zip"
	if (-not (Test-Path -LiteralPath $distArchivePath -PathType Leaf)) {
		throw "Expected dist installer archive for version $nextVersion."
	}

	$rootHash = (Get-FileHash -LiteralPath $rootArchivePath -Algorithm SHA256).Hash
	$distHash = (Get-FileHash -LiteralPath $distArchivePath -Algorithm SHA256).Hash
	if ($rootHash -cne $distHash) {
		throw 'Root and dist installer archives do not match.'
	}
}

if (-not (Test-Path -LiteralPath $rootArchivePath -PathType Leaf)) {
	throw "Expected root installer archive for version $nextVersion."
}

Add-Type -AssemblyName System.IO.Compression
$archive = [System.IO.Compression.ZipFile]::OpenRead($rootArchivePath)
try {
	$entryNames = @($archive.Entries | ForEach-Object { $_.FullName })
	if ($entryNames.Count -eq 0 -or @($entryNames | Where-Object { $_ -notmatch '^qvapay-woocommerce/' }).Count -gt 0) {
		throw 'Installer ZIP must contain files under exactly one qvapay-woocommerce/ top-level directory.'
	}

	foreach ($requiredEntry in @(
		"$pluginSlug/qvapay-woocommerce.php",
		"$pluginSlug/readme.txt",
		"$pluginSlug/uninstall.php"
	)) {
		if ($entryNames -notcontains $requiredEntry) {
			throw "Installer ZIP is missing required entry '$requiredEntry'."
		}
	}

	$pluginEntry = $archive.GetEntry("$pluginSlug/qvapay-woocommerce.php")
	$reader = New-Object System.IO.StreamReader($pluginEntry.Open())
	try {
		$packagedPluginContents = $reader.ReadToEnd()
	}
	finally {
		$reader.Dispose()
	}

	$packagedVersionMatch = [regex]::Match($packagedPluginContents, $headerPattern)
	$packagedConstantMatch = [regex]::Match($packagedPluginContents, $constantPattern)
	if (
		-not $packagedVersionMatch.Success -or
		$packagedVersionMatch.Groups[1].Value -cne $nextVersion -or
		-not $packagedConstantMatch.Success -or
		$packagedConstantMatch.Groups[1].Value -cne $nextVersion
	) {
		throw 'Packaged plugin header and version constant do not match the prepared release version.'
	}

	$readmeEntry = $archive.GetEntry("$pluginSlug/readme.txt")
	$readmeReader = New-Object System.IO.StreamReader($readmeEntry.Open())
	try {
		$packagedReadme = $readmeReader.ReadToEnd()
	}
	finally {
		$readmeReader.Dispose()
	}

	$packagedStableTagMatch = [regex]::Match($packagedReadme, $stableTagPattern)
	if (-not $packagedStableTagMatch.Success -or $packagedStableTagMatch.Groups[1].Value -cne $nextVersion) {
		throw 'Packaged readme stable tag does not match the prepared release version.'
	}
}
finally {
	$archive.Dispose()
}

if ($ValidateExisting) {
	Write-Output "Validated existing $pluginSlug $nextVersion."
}
else {
	Write-Output "Prepared and validated $pluginSlug $nextVersion."
}

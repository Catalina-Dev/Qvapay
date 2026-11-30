param(
	[Parameter(Mandatory = $true)]
	[string]$ProjectRoot,
	[Parameter(Mandatory = $true)]
	[string]$SourceSha
)

$ErrorActionPreference = 'Stop'

$projectPath = (Resolve-Path -LiteralPath $ProjectRoot).Path
$pluginSlug = 'qvapay-woocommerce'
$repository = 'Catalina-Dev/Qvapay'
$pluginPath = Join-Path $projectPath 'qvapay-woocommerce.php'
$prepareScript = Join-Path $projectPath 'scripts\prepare-release.ps1'

if ($SourceSha -notmatch '^[0-9a-f]{40}$') {
	throw 'The source commit must be a full Git SHA-1 value.'
}
if ($env:GITHUB_REPOSITORY -cne $repository) {
	throw "This release workflow is restricted to $repository."
}
if ([string]::IsNullOrWhiteSpace($env:GH_TOKEN)) {
	throw 'GH_TOKEN is required to publish the GitHub Release.'
}
if (-not (Test-Path -LiteralPath $prepareScript -PathType Leaf)) {
	throw "Release preparation script '$prepareScript' was not found."
}

function Invoke-Git {
	param(
		[string[]]$Arguments,
		[switch]$AllowFailure
	)

	$previousErrorActionPreference = $ErrorActionPreference
	try {
		$ErrorActionPreference = 'Continue'
		$output = & git -C $script:projectPath @Arguments 2>&1
		$exitCode = $LASTEXITCODE
	}
	finally {
		$ErrorActionPreference = $previousErrorActionPreference
	}

	$result = [pscustomobject]@{
		ExitCode = $exitCode
		Output   = ($output -join "`n").Trim()
	}
	if ($exitCode -ne 0 -and -not $AllowFailure) {
		throw "Git command failed: git $($Arguments -join ' ')`n$($result.Output)"
	}

	return $result
}

function Invoke-Gh {
	param(
		[string[]]$Arguments,
		[switch]$AllowFailure
	)

	$previousErrorActionPreference = $ErrorActionPreference
	try {
		$ErrorActionPreference = 'Continue'
		$output = & gh @Arguments 2>&1
		$exitCode = $LASTEXITCODE
	}
	finally {
		$ErrorActionPreference = $previousErrorActionPreference
	}

	$result = [pscustomobject]@{
		ExitCode = $exitCode
		Output   = ($output -join "`n").Trim()
	}
	if ($exitCode -ne 0 -and -not $AllowFailure) {
		throw "GitHub CLI command failed: gh $($Arguments -join ' ')`n$($result.Output)"
	}

	return $result
}

function Get-PluginVersion {
	$contents = [System.IO.File]::ReadAllText($script:pluginPath)
	$match = [regex]::Match($contents, '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$')
	if (-not $match.Success) {
		throw 'Could not read the plugin version from its header.'
	}

	return $match.Groups[1].Value
}

function Get-GitHubRelease {
	param(
		[string]$Tag,
		[string]$Repo
	)

	$result = Invoke-Gh -Arguments @(
		'release',
		'view',
		$Tag,
		'--repo',
		$Repo,
		'--json',
		'tagName,isDraft,isPrerelease,assets'
	) -AllowFailure

	if (0 -ne $result.ExitCode) {
		if ($result.Output -match '(?i)release not found|HTTP 404') {
			return $null
		}

		throw "Could not query GitHub Release '$Tag'.`n$($result.Output)"
	}

	try {
		$release = $result.Output | ConvertFrom-Json
	}
	catch {
		throw "GitHub returned invalid metadata for release '$Tag'."
	}

	if (
		$null -eq $release -or
		$release.tagName -cne $Tag -or
		-not ($release.PSObject.Properties.Name -contains 'isDraft') -or
		-not ($release.PSObject.Properties.Name -contains 'isPrerelease') -or
		-not ($release.PSObject.Properties.Name -contains 'assets')
	) {
		throw "GitHub returned incomplete metadata for release '$Tag'."
	}

	return $release
}

function Test-ReleaseAsset {
	param(
		[object]$Release,
		[string]$AssetName,
		[long]$ExpectedSize
	)

	$matchingAssets = @($Release.assets | Where-Object { $_.name -ceq $AssetName })
	if ($matchingAssets.Count -eq 0) {
		return $false
	}
	if ($matchingAssets.Count -ne 1 -or [long]$matchingAssets[0].size -ne $ExpectedSize) {
		throw "Release '$($Release.tagName)' contains an unexpected asset named '$AssetName'."
	}

	return $true
}

$status = Invoke-Git -Arguments @('status', '--porcelain', '--untracked-files=no')
if (-not [string]::IsNullOrWhiteSpace($status.Output)) {
	throw 'Release workflow requires a clean tracked working tree.'
}

$null = Invoke-Git -Arguments @('fetch', 'origin', 'main', '--tags')
$null = Invoke-Git -Arguments @('merge-base', '--is-ancestor', $SourceSha, 'refs/remotes/origin/main')
$marker = "Release-Source-SHA: $SourceSha"
$matches = Invoke-Git -Arguments @(
	'log',
	'refs/remotes/origin/main',
	'--fixed-strings',
	'--grep',
	$marker,
	'--format=%H'
)
$releaseCommits = @($matches.Output -split '\r?\n' | Where-Object { $_ -match '^[0-9a-f]{40}$' })

if ($releaseCommits.Count -gt 1) {
	throw "More than one release commit references source $SourceSha."
}

if ($releaseCommits.Count -eq 1) {
	$releaseCommit = $releaseCommits[0]
	$commitMessage = (Invoke-Git -Arguments @('show', '-s', '--format=%B', $releaseCommit)).Output
	if ($commitMessage -notmatch "(?m)^Release-Source-SHA: $([regex]::Escape($SourceSha))$") {
		throw "Existing release commit for source $SourceSha has an invalid marker."
	}

	$null = Invoke-Git -Arguments @('checkout', '--detach', $releaseCommit)
	$version = Get-PluginVersion
	& $prepareScript -ProjectRoot $projectPath -ValidateExisting
}
else {
	$currentBranch = (Invoke-Git -Arguments @('rev-parse', '--abbrev-ref', 'HEAD')).Output
	if ('main' -cne $currentBranch) {
		throw "Expected to prepare the release from main, found '$currentBranch'."
	}

	$localHead = (Invoke-Git -Arguments @('rev-parse', 'HEAD')).Output
	$remoteHead = (Invoke-Git -Arguments @('rev-parse', 'refs/remotes/origin/main')).Output
	if ($localHead -cne $remoteHead) {
		throw 'Checked-out main is not the latest origin/main after entering the release queue.'
	}

	& $prepareScript -ProjectRoot $projectPath
	$version = Get-PluginVersion
	if ($version -notmatch '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$') {
		throw "Prepared plugin version '$version' is not a stable patch version."
	}

	$archivePath = Join-Path $projectPath "$pluginSlug-$version.zip"
	if (-not (Test-Path -LiteralPath $archivePath -PathType Leaf)) {
		throw "Prepared installer '$archivePath' was not found."
	}

	$null = Invoke-Git -Arguments @(
		'add',
		'--',
		'qvapay-woocommerce.php',
		'readme.txt',
		"$pluginSlug-$version.zip"
	)
	$null = Invoke-Git -Arguments @(
		'-c',
		'user.name=github-actions[bot]',
		'-c',
		'user.email=41898282+github-actions[bot]@users.noreply.github.com',
		'commit',
		'-m',
		"chore(release): v$version",
		'-m',
		$marker
	)
	$releaseCommit = (Invoke-Git -Arguments @('rev-parse', 'HEAD')).Output
	$null = Invoke-Git -Arguments @('push', 'origin', 'HEAD:refs/heads/main')
}

$tag = "v$version"
$archivePath = Join-Path $projectPath "$pluginSlug-$version.zip"
if (-not (Test-Path -LiteralPath $archivePath -PathType Leaf)) {
	throw "Installer '$archivePath' was not found for release '$tag'."
}

$remoteTagResult = Invoke-Git -Arguments @(
	'ls-remote',
	'--tags',
	'origin',
	"refs/tags/$tag",
	"refs/tags/$tag^{}"
)
$remoteTagLines = @($remoteTagResult.Output -split '\r?\n' | Where-Object { $_ -match '^[0-9a-f]{40}\s+refs/tags/' })
if ($remoteTagLines.Count -gt 0) {
	$existingTagCommit = (Invoke-Git -Arguments @('rev-parse', "$tag^{commit}")).Output
	if ($existingTagCommit -cne $releaseCommit) {
		throw "Remote tag '$tag' already points to a different commit; refusing to move it."
	}
}
else {
	$localTag = (Invoke-Git -Arguments @('tag', '--list', $tag)).Output
	if ([string]::IsNullOrWhiteSpace($localTag)) {
		$null = Invoke-Git -Arguments @(
			'-c',
			'user.name=github-actions[bot]',
			'-c',
			'user.email=41898282+github-actions[bot]@users.noreply.github.com',
			'tag',
			'-a',
			$tag,
			'-m',
			"QvaPay release $tag",
			$releaseCommit
		)
	}
	else {
		$localTagCommit = (Invoke-Git -Arguments @('rev-parse', "$tag^{commit}")).Output
		if ($localTagCommit -cne $releaseCommit) {
			throw "Local tag '$tag' already points to a different commit; refusing to move it."
		}
	}

	$null = Invoke-Git -Arguments @('push', 'origin', "refs/tags/$tag")
}

$assetName = "$pluginSlug-$version.zip"
$assetSize = (Get-Item -LiteralPath $archivePath).Length
$release = Get-GitHubRelease -Tag $tag -Repo $repository
if ($null -eq $release) {
	$null = Invoke-Gh -Arguments @(
		'release',
		'create',
		$tag,
		$archivePath,
		'--repo',
		$repository,
		'--verify-tag',
		'--generate-notes',
		'--title',
		"QvaPay $version"
	)
	$release = Get-GitHubRelease -Tag $tag -Repo $repository
	if ($null -eq $release) {
		throw "GitHub did not create release '$tag'."
	}
}
elseif ($release.isPrerelease) {
	throw "Release '$tag' is marked as a prerelease; refusing to publish it as stable."
}
elseif ($release.isDraft) {
	if (-not (Test-ReleaseAsset -Release $release -AssetName $assetName -ExpectedSize $assetSize)) {
		$null = Invoke-Gh -Arguments @('release', 'upload', $tag, $archivePath, '--repo', $repository)
	}

	$null = Invoke-Gh -Arguments @(
		'release',
		'edit',
		$tag,
		'--repo',
		$repository,
		'--verify-tag',
		'--draft=false',
		'--title',
		"QvaPay $version"
	)
	$release = Get-GitHubRelease -Tag $tag -Repo $repository
}

if ($null -eq $release -or $release.isDraft -or $release.isPrerelease) {
	throw "Release '$tag' was not published as a stable release."
}
if (-not (Test-ReleaseAsset -Release $release -AssetName $assetName -ExpectedSize $assetSize)) {
	throw "Published release '$tag' is missing its matching installer asset."
}

Write-Output "Published and verified $repository $tag ($assetName)."

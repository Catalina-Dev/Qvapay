$ErrorActionPreference = 'Stop'

function Invoke-TestGit {
	param(
		[string]$WorkingDirectory,
		[string[]]$Arguments
	)

	Push-Location $WorkingDirectory
	$previousErrorActionPreference = $ErrorActionPreference
	try {
		$ErrorActionPreference = 'Continue'
		$output = & git @Arguments 2>&1
		$exitCode = $LASTEXITCODE
	}
	finally {
		$ErrorActionPreference = $previousErrorActionPreference
		Pop-Location
	}

	if ($exitCode -ne 0) {
		throw "Git failed: git $($Arguments -join ' ')`n$($output -join "`n")"
	}

	return ($output -join "`n").Trim()
}

function Assert-Equal {
	param(
		[string]$Expected,
		[string]$Actual,
		[string]$Message
	)

	if ($Expected -cne $Actual) {
		throw "$Message Expected '$Expected', got '$Actual'."
	}
}

function Get-NextPatchVersion {
	param([string]$Version)

	$parts = $Version.Split('.')
	return '{0}.{1}.{2}' -f [long]$parts[0], [long]$parts[1], ([long]$parts[2] + 1)
}

$repositoryRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$temporaryRoot = Join-Path ([System.IO.Path]::GetTempPath()) ("qvapay-release-workflow-" + [guid]::NewGuid().ToString('N'))
$workingRepository = Join-Path $temporaryRoot 'working'
$bareRepository = Join-Path $temporaryRoot 'origin.git'
$mockBin = Join-Path $temporaryRoot 'mock-bin'
$githubStatePath = Join-Path $temporaryRoot 'releases.json'
$failOnceMarker = Join-Path $temporaryRoot 'fail-once'
$previousEnvironment = @{}

foreach ($name in @('PATH', 'GITHUB_REPOSITORY', 'GH_TOKEN', 'FAKE_GH_STATE', 'FAKE_GH_FAIL_ONCE_MARKER', 'FAKE_GH_FAIL_CREATE_ONCE')) {
	$previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}

try {
	if (-not (Test-Path -LiteralPath (Join-Path $repositoryRoot 'scripts\prepare-release.ps1'))) {
		throw 'Release preparation script is not implemented.'
	}
	if (-not (Test-Path -LiteralPath (Join-Path $repositoryRoot 'scripts\publish-release.ps1'))) {
		throw 'Release publisher script is not implemented.'
	}
	$workflowPath = Join-Path $repositoryRoot '.github\workflows\release.yml'
	if (-not (Test-Path -LiteralPath $workflowPath -PathType Leaf)) {
		throw 'GitHub release workflow is not implemented.'
	}
	$workflow = [System.IO.File]::ReadAllText($workflowPath)
	if (
		$workflow -notmatch '(?s)on:\s+push:\s+branches:\s+- main' -or
		-not $workflow.Contains("  queue: max") -or
		-not $workflow.Contains("      contents: write") -or
		$workflow -notmatch 'actions/checkout@11bd71901bbe5b1630ceea73d27597364c9af683'
	) {
		throw 'GitHub release workflow is missing its branch, queue, permission, or pinned-checkout safeguards.'
	}

	$sourcePlugin = [System.IO.File]::ReadAllText((Join-Path $repositoryRoot 'qvapay-woocommerce.php'))
	$sourceVersionMatch = [regex]::Match($sourcePlugin, '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$')
	if (-not $sourceVersionMatch.Success) {
		throw 'Could not read the source plugin version for release sequence tests.'
	}
	$expectedVersions = @()
	$expectedVersion = $sourceVersionMatch.Groups[1].Value
	for ($index = 0; $index -lt 3; $index++) {
		$expectedVersion = Get-NextPatchVersion -Version $expectedVersion
		$expectedVersions += $expectedVersion
	}

	New-Item -ItemType Directory -Path $temporaryRoot -Force | Out-Null
	New-Item -ItemType Directory -Path $mockBin -Force | Out-Null
	& git init --bare --initial-branch=main $bareRepository | Out-Null
	if ($LASTEXITCODE -ne 0) {
		throw 'Could not initialize the temporary bare repository.'
	}

	New-Item -ItemType Directory -Path $workingRepository -Force | Out-Null
	foreach ($relativePath in @('qvapay-woocommerce.php', 'readme.txt', 'build.ps1', 'uninstall.php')) {
		Copy-Item -LiteralPath (Join-Path $repositoryRoot $relativePath) -Destination $workingRepository
	}
	foreach ($relativePath in @('assets', 'includes', 'scripts')) {
		Copy-Item -LiteralPath (Join-Path $repositoryRoot $relativePath) -Destination $workingRepository -Recurse
	}

	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('init', '--initial-branch=main') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('config', 'user.name', 'Release Test') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('config', 'user.email', 'release-test@example.invalid') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('remote', 'add', 'origin', $bareRepository) | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('add', '--all') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('commit', '-m', 'Initial source state') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('push', '--set-upstream', 'origin', 'main') | Out-Null
	$firstSourceSha = Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('rev-parse', 'HEAD')

	@'
$ErrorActionPreference = 'Stop'
$arguments = @($args)
$statePath = $env:FAKE_GH_STATE
$state = if (Test-Path -LiteralPath $statePath) {
	Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json
}
else {
	[pscustomobject]@{ releases = @() }
}

function Save-State {
	[System.IO.File]::WriteAllText($statePath, ($state | ConvertTo-Json -Depth 10), (New-Object System.Text.UTF8Encoding($false)))
}

function Get-Release {
	param([string]$Tag)
	return @($state.releases | Where-Object { $_.tagName -ceq $Tag }) | Select-Object -First 1
}

if ($arguments.Count -lt 3 -or $arguments[0] -cne 'release') {
	throw "Unsupported mock gh command: $($arguments -join ' ')"
}

$operation = $arguments[1]
$tag = $arguments[2]
switch ($operation) {
	'view' {
		$release = Get-Release -Tag $tag
		if ($null -eq $release) {
			[Console]::Error.WriteLine('release not found')
			exit 1
		}
		$release | ConvertTo-Json -Depth 10 -Compress
		exit 0
	}
	'create' {
		$zipPath = $arguments[3]
		$release = [pscustomobject]@{
			tagName = $tag
			isDraft = $false
			isPrerelease = $false
			assets = @()
		}
		if ($env:FAKE_GH_FAIL_CREATE_ONCE -eq 'true' -and -not (Test-Path -LiteralPath $env:FAKE_GH_FAIL_ONCE_MARKER)) {
			$release.isDraft = $true
			$state.releases += $release
			Save-State
			New-Item -ItemType File -Path $env:FAKE_GH_FAIL_ONCE_MARKER | Out-Null
			[Console]::Error.WriteLine('simulated upload interruption')
			exit 1
		}
		$release.assets = @([pscustomobject]@{ name = [System.IO.Path]::GetFileName($zipPath); size = (Get-Item -LiteralPath $zipPath).Length })
		$state.releases += $release
		Save-State
		exit 0
	}
	'upload' {
		$release = Get-Release -Tag $tag
		if ($null -eq $release) {
			throw "Release '$tag' was not found."
		}
		$zipPath = $arguments[3]
		$release.assets = @($release.assets) + @([pscustomobject]@{ name = [System.IO.Path]::GetFileName($zipPath); size = (Get-Item -LiteralPath $zipPath).Length })
		Save-State
		exit 0
	}
	'edit' {
		$release = Get-Release -Tag $tag
		if ($null -eq $release) {
			throw "Release '$tag' was not found."
		}
		$release.isDraft = $false
		Save-State
		exit 0
	}
	default {
		throw "Unsupported mock gh operation: $operation"
	}
}
'@ | Set-Content -LiteralPath (Join-Path $mockBin 'gh-mock.ps1') -Encoding UTF8

	@'
@echo off
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0gh-mock.ps1" %*
exit /b %errorlevel%
'@ | Set-Content -LiteralPath (Join-Path $mockBin 'gh.cmd') -Encoding ASCII

	$env:PATH = "$mockBin;$env:PATH"
	$env:GITHUB_REPOSITORY = 'Catalina-Dev/Qvapay'
	$env:GH_TOKEN = 'test-token-not-a-credential'
	$env:FAKE_GH_STATE = $githubStatePath
	$env:FAKE_GH_FAIL_ONCE_MARKER = $failOnceMarker
	$publisherPath = Join-Path $workingRepository 'scripts\publish-release.ps1'

	function Invoke-Publish {
		param([string]$SourceSha)
		& $script:publisherPath -ProjectRoot $script:workingRepository -SourceSha $SourceSha
	}

	Invoke-Publish -SourceSha $firstSourceSha
	$firstVersion = [regex]::Match((Get-Content -LiteralPath (Join-Path $workingRepository 'qvapay-woocommerce.php') -Raw), '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$').Groups[1].Value
	Assert-Equal $expectedVersions[0] $firstVersion 'The first main push did not increment the patch version.'

	Invoke-Publish -SourceSha $firstSourceSha
	$afterRetry = Get-Content -LiteralPath $githubStatePath -Raw | ConvertFrom-Json
	Assert-Equal '1' ([string]@($afterRetry.releases).Count) 'Retry created a duplicate release.'
	Assert-Equal $expectedVersions[0] ([regex]::Match((Get-Content -LiteralPath (Join-Path $workingRepository 'qvapay-woocommerce.php') -Raw), '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$').Groups[1].Value) 'Retry incremented the version twice.'

	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('checkout', 'main') | Out-Null
	[System.IO.File]::WriteAllText((Join-Path $workingRepository 'source-change.txt'), 'second source push', (New-Object System.Text.UTF8Encoding($false)))
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('add', 'source-change.txt') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('commit', '-m', 'Add second source change') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('push', 'origin', 'main') | Out-Null
	$secondSourceSha = Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('rev-parse', 'HEAD')
	Invoke-Publish -SourceSha $secondSourceSha
	Assert-Equal $expectedVersions[1] ([regex]::Match((Get-Content -LiteralPath (Join-Path $workingRepository 'qvapay-woocommerce.php') -Raw), '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$').Groups[1].Value) 'Second push did not increment the patch.'

	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('checkout', 'main') | Out-Null
	[System.IO.File]::WriteAllText((Join-Path $workingRepository 'source-change.txt'), 'third source push', (New-Object System.Text.UTF8Encoding($false)))
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('add', 'source-change.txt') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('commit', '-m', 'Add third source change') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('push', 'origin', 'main') | Out-Null
	$thirdSourceSha = Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('rev-parse', 'HEAD')
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('config', '--unset', 'user.name') | Out-Null
	Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('config', '--unset', 'user.email') | Out-Null

	$env:FAKE_GH_FAIL_CREATE_ONCE = 'true'
	$interruptedAsExpected = $false
	try {
		Invoke-Publish -SourceSha $thirdSourceSha
	}
	catch {
		$interruptedAsExpected = $true
	}
	finally {
		$env:FAKE_GH_FAIL_CREATE_ONCE = $null
	}
	if (-not $interruptedAsExpected) {
		throw 'Simulated release interruption should fail the first run.'
	}

	Invoke-Publish -SourceSha $thirdSourceSha
	$finalState = Get-Content -LiteralPath $githubStatePath -Raw | ConvertFrom-Json
	Assert-Equal '3' ([string]@($finalState.releases).Count) 'Sequential pushes and retry produced an unexpected release count.'
	Assert-Equal $expectedVersions[2] ([regex]::Match((Get-Content -LiteralPath (Join-Path $workingRepository 'qvapay-woocommerce.php') -Raw), '(?m)^\s*\* Version:\s*(\d+\.\d+\.\d+)\s*$').Groups[1].Value) 'Retry after release interruption incremented the patch twice.'

	foreach ($expectedTag in @($expectedVersions | ForEach-Object { "v$_" })) {
		$tagRows = Invoke-TestGit -WorkingDirectory $workingRepository -Arguments @('ls-remote', '--tags', 'origin', "refs/tags/$expectedTag", "refs/tags/$expectedTag^{}")
		if ([string]::IsNullOrWhiteSpace($tagRows)) {
			throw "Expected remote tag '$expectedTag' was not created."
		}
	}

	Write-Output 'Release workflow tests passed.'
}
finally {
	foreach ($name in $previousEnvironment.Keys) {
		[Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], 'Process')
	}

	if (Test-Path -LiteralPath $temporaryRoot -PathType Container) {
		Remove-Item -LiteralPath $temporaryRoot -Recurse -Force
	}
}

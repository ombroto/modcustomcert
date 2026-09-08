<#
.SYNOPSIS
    Builds the distribution zips for the customized mod_customcert and its TTE element.

.DESCRIPTION
    Moodle's "Install plugin from ZIP file" reads the single top-level directory of the
    archive as the plugin directory and expects <rootdir>/version.php to sit directly
    inside it. The component declared in that version.php is what makes Moodle detect the
    plugin type automatically, and its last part must equal the root directory name:

        mod_customcert          -> customcert/version.php
        customcertelement_tte   -> tte/version.php

    Packing an extra wrapper directory (customcert/ inside a release-named folder) makes
    Moodle report "File version.php not found" and forces a manual, wrong type choice.

    Entries are written by hand through System.IO.Compression so the archive always uses
    forward slashes, which Moodle's unzip requires.
#>

[CmdletBinding()]
param(
    [string]$RepoRoot = (Split-Path -Parent $PSScriptRoot)
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$customcert = Join-Path $RepoRoot 'mod_customcert_moodle42_2023042419\customcert'
$tte        = Join-Path $customcert 'element\tte'

function New-PluginZip {
    param(
        [Parameter(Mandatory)][string]$SourceDir,   # the plugin directory itself
        [Parameter(Mandatory)][string]$RootName,    # top-level directory name inside the zip
        [Parameter(Mandatory)][string]$Destination,
        [string[]]$ExcludeRelative = @()
    )

    $SourceDir = (Resolve-Path $SourceDir).Path
    $versionFile = Join-Path $SourceDir 'version.php'
    if (-not (Test-Path $versionFile)) {
        throw "No version.php in $SourceDir - that directory is not a plugin root."
    }

    # The component's plugin name has to match the root directory name or Moodle rejects it.
    $component = (Select-String -Path $versionFile -Pattern "component\s*=\s*'([^']+)'").Matches[0].Groups[1].Value
    $pluginName = $component.Substring($component.IndexOf('_') + 1)
    if ($pluginName -ne $RootName) {
        throw "Component '$component' expects root directory '$pluginName', not '$RootName'."
    }

    if (Test-Path $Destination) { Remove-Item $Destination -Force }
    $skip = $ExcludeRelative | ForEach-Object { $_.Replace('/', '\') }

    $zip = [System.IO.Compression.ZipFile]::Open($Destination, 'Create')
    try {
        foreach ($file in Get-ChildItem -Path $SourceDir -Recurse -File -Force) {
            $relative = $file.FullName.Substring($SourceDir.Length + 1)
            if ($skip -contains $relative) { continue }
            $entryName = "$RootName/" + $relative.Replace('\', '/')
            [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $zip, $file.FullName, $entryName, 'Optimal')
        }
    } finally {
        $zip.Dispose()
    }

    Write-Host "$component -> $Destination ($RootName/version.php present)"
}

# The element ships on its own so it can be installed into an existing customcert.
New-PluginZip -SourceDir $tte -RootName 'tte' `
    -Destination (Join-Path $customcert 'element\tte.zip')

# The full module bundles the element; the stray element zip stays out of it.
# The source now targets Moodle 4.1 and above, so this supersedes the frozen
# mod_customcert_moodle42_2023042419.zip, which is kept only as the 4.2-era archive.
New-PluginZip -SourceDir $customcert -RootName 'customcert' `
    -Destination (Join-Path $RepoRoot 'mod_customcert_moodle41_2023042419.zip') `
    -ExcludeRelative @('element/tte.zip')

# Copies for each Moodle line the site admins are asked to install onto. The contents
# are deliberately identical: $plugin->requires is a floor, not a ceiling, so the one
# build that declares 4.1 installs on every later release too. Raising the floor per
# file would only stop the file installing on older sites, and would mean guessing
# version numbers for releases that cannot be checked from here.
$dist = Join-Path $RepoRoot 'dist'
if (-not (Test-Path $dist)) { [void](New-Item -ItemType Directory -Path $dist) }

$built = Join-Path $RepoRoot 'mod_customcert_moodle41_2023042419.zip'
foreach ($line in '41', '42', '45', '52') {
    $target = Join-Path $dist "mod_customcert_tte_moodle$line.zip"
    Copy-Item -Path $built -Destination $target -Force
    Write-Host "dist -> $target"
}

Copy-Item -Path (Join-Path $customcert 'element\tte.zip') `
    -Destination (Join-Path $dist 'customcertelement_tte.zip') -Force
Write-Host "dist -> $(Join-Path $dist 'customcertelement_tte.zip')"

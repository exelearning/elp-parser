# Supported formats

## Legacy eXeLearning 2.x

Legacy projects contain `contentv3.xml` and are reported with:

- format family: `legacy`;
- content format: `legacy-contentv3`;
- compatibility major: `2`.

## Modern ODE packages

Modern projects contain `content.xml` with ODE root version `2.0`.

eXeLearning 3 and 4 use the same XML format family. The parser reports application/package compatibility separately from the ODE format version.

Useful APIs:

```php
$parser->getFormatFamily();
$parser->getFormatVersion();
$parser->getApplicationVersion();
$parser->getPackageProfile();
$parser->getResourceProfile();
$parser->getVersionInfo();
```

Modern packages support both the historical `eXeVersion` resource key and the current `exe_version` key.

## Wrapped and nested packages

As in eXeLearning's importer, when there is no `content.xml` or `contentv3.xml` at the root of the ZIP:

- if every entry lives under one folder (GitHub's "Download ZIP", a folder compressed with macOS Finder), the folder is stripped from every name; `__MACOSX/` and `._*` entries are ignored;
- if the ZIP holds exactly one `.elp`/`.elpx` at its root, that package is copied to a temporary file, under the same limits and safety checks, and read instead. This happens one level down at most, and a ZIP with several packages is refused with `UnsupportedFormatException`.

`getArchiveEntries()`, `getEntryContents()` and `extract()` refer to the package itself, not to the ZIP around it. So do the archive hash and the source extension of a nested package; a package wrapped in a folder has no file of its own, so its hash is the ZIP's.

## Resources

The parser recognizes both common v3 UUID-style resource directories and the v4 resource-tree convention under `content/resources/`.

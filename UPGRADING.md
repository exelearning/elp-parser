# Upgrading

## Compatibility policy

Public methods and documented array/JSON fields are intended to follow Semantic Versioning.

Minor releases may add:

- new getters and model types;
- new optional diagnostics;
- new manifest fields;
- support for additional eXeLearning package conventions.

Breaking changes to existing public methods or documented output contracts should be reserved for a major release.

## `ElpParser.php` removed

`src/ElpParser.php` and `src/ELPParser.php` differed only in case, which breaks checkouts on macOS and Windows (#42). Only `src/ELPParser.php`, the file Composer's PSR-4 autoloader loads for `Exelearning\ELPParser`, is kept.

- **Composer users:** nothing to do.
- **Direct includes** of `src/ElpParser.php` (the class file up to v1.0.0) on a case-sensitive file system: include `src/ELPParser.php` instead.
- **An existing clone on macOS or Windows:** both names are one file there, so the pull that deletes `ElpParser.php` can delete the class file too. Restore it with `git checkout -- src/ELPParser.php`.

## Structural validation errors

`validate()` now fails `content.xml` projects with no `<odeNavStructures>` element (`missing_nav_structures`) or with a page that has no `<odePageId>` (`missing_page_id`, a warning before). eXeLearning never writes either, its validator rejects both, and it cannot import a page without an id. If you accepted such packages, check for these two codes. Legacy `contentv3.xml` projects keep `missing_page_id` as a warning.

## Deprecations

Deprecated APIs should remain available for at least one minor release cycle where practical and should document their replacement.

## Format versions

The eXeLearning application version and the package/XML format version are separate concepts. eXeLearning 3 and 4 both use the modern ODE `content.xml` format with root format version `2.0`. Use `getFormatVersion()`, `getApplicationVersion()` and `getVersionInfo()` instead of deriving one concept from another.

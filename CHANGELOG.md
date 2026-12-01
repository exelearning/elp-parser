# Changelog

This project follows Semantic Versioning for its public API.

## Unreleased

See the current pull requests and GitHub release notes for changes not yet published.

### Removed

- `src/ElpParser.php`, a compatibility file that only included `src/ELPParser.php`. The two names differ only in case, so on macOS and Windows only one of them survived a checkout and the class could not be found (#42). Code that loads the library through Composer is not affected. Code that includes `src/ElpParser.php` by path (the class file up to v1.0.0) must include `src/ELPParser.php` instead; on macOS and Windows that include already worked. See [UPGRADING.md](UPGRADING.md#elpparserphp-removed).

## Published releases

Release notes attached to GitHub tags are the authoritative historical changelog for published versions. This file will be maintained prospectively for notable API additions, deprecations, fixes and security changes.

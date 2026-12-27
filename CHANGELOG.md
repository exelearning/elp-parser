# Changelog

This project follows Semantic Versioning for its public API.

## Unreleased

See the current pull requests and GitHub release notes for changes not yet published.

## 1.1.3 - 2026-12-27

### Fixed

- The state of games kept as plain JSON (flip cards, before/after, drag and drop, relate, trivial, math operations, periodic table…) is read when a text of the game has HTML. It was cut at the first closing tag and reported as `invalid_idevice_state`.
- The state of rubrics with accents or emoji is read.
- The state of games of more than 1 MB, for example with embedded images, is read. It was left empty without a warning.

## 1.1.2 - 2026-12-27

### Fixed

- Correct packages were reported as not valid because a MIME type, a download name, a line of code or a file name in a sentence was taken for a missing file. Names with spaces are now found whole.
- `getAssets()` finds the files with spaces or parentheses in their name.
- An empty file (0 bytes) is refused and left in its place: opening it deleted it from the disk.
- Packages with long texts without spaces, such as embedded images, are read in linear time: some took more than 12 seconds.

### Changed

- `validate()` reports `missing_asset` (error) only for certain references: a path of the package outside a sentence, or the value of `src`, `href`, `poster` or `data`. Any other text that looks like a file name gives `possible_missing_asset`, a warning that does not make the package invalid. `getBrokenReferences()` lists both, with a new `certain` key, and `getMissingAssets()` only the certain ones.

## 1.1.1 - 2026-12-02

### Fixed

- The class could not be loaded on macOS and Windows: `src/ELPParser.php` and `src/ElpParser.php` differed only in case (#42).
- DataGame state of XOR-obfuscated games (quick-questions, guess, crossword, sort and about 15 more) is decoded as eXeLearning writes it instead of being reported as `invalid_idevice_state`, and plain-JSON games keep their strings intact (#43).

### Added

- `ELPParser::hasNavigationStructure()`: whether `content.xml` has the `<odeNavStructures>` element (#44).
- Packages are found the way eXeLearning finds them: a ZIP whose entries all live under one folder (GitHub's "Download ZIP", a compressed folder; macOS `__MACOSX/` and `._*` entries are ignored) is read without that folder, and a ZIP whose only package is one `.elp`/`.elpx` at its root is read in its place, one level down at most. Entry names, `extract()` and the hash of a nested package refer to the package itself. More than one nested package is refused (#45).

### Changed

- `validate()` reports two structural defects of `content.xml` projects as errors, so such projects are no longer `valid` (#44): a missing `<odeNavStructures>` element (new `missing_nav_structures`) and a page without `<odePageId>` (`missing_page_id`, a warning until now; it stays one for legacy `contentv3.xml` projects). eXeLearning's validator rejects both, and eXeLearning 4.0.6 cannot import the second. See [UPGRADING.md](UPGRADING.md#structural-validation-errors).

### Removed

- `src/ElpParser.php`, a compatibility file that only included `src/ELPParser.php`. The two names differ only in case, so on macOS and Windows only one of them survived a checkout and the class could not be found (#42). Code that loads the library through Composer is not affected. Code that includes `src/ElpParser.php` by path (the class file up to v1.0.0) must include `src/ELPParser.php` instead; on macOS and Windows that include already worked. See [UPGRADING.md](UPGRADING.md#elpparserphp-removed).

## Published releases

Release notes attached to GitHub tags are the authoritative historical changelog for published versions. This file will be maintained prospectively for notable API additions, deprecations, fixes and security changes.

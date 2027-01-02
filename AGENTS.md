# AGENTS.md

PHP library, published as a Composer package, that reads eXeLearning projects: `.elpx` and the modern
`.elp` (`content.xml`), and legacy 2.x `.elp` (`contentv3.xml`). It inspects, parses, validates, compares and
extracts them. It does not write packages.

## Map

- `src/ELPParser.php`: the public facade. Instances do not change after construction, so results are cached.
- `src/Archive/`: ZIP access and its limits. `src/Support/XmlLoader.php`: the only way to load XML.
- `src/Parser/`: `OdeParser` for modern packages, `LegacyParser` for 2.x, and decoders for iDevice state.
- `src/Model/`, `src/Asset/`, `src/Reference/`: typed objects, and asset and internal-link references.
- `src/Validation/`, `src/Diff/`, `src/Fingerprint/`: diagnostics, project comparison and fingerprints.
- `src/Cli/Application.php`, `bin/elp-parser`: command line.
- `schema/`: JSON schema of the detailed export, a public contract.
- `docs/`: MkDocs site, in English. `examples/`: one script per feature.

## Commands

```bash
composer install
composer test                                  # Pest
vendor/bin/pest tests/Unit/CorpusTest.php      # one file
composer test:coverage                         # fails under 90%
composer lint && composer analyse              # composer fix applies the style
```

`CorpusTest` is skipped unless `ELPX_TEST_CORPUS` points at the `corpus/` folder of elpx-test-corpus, at the
tag set in `.github/workflows/tests.yml`. Set it when you touch parsing, validation or `diff`. Mutation tests
run in CI on the changed code: see [docs/mutation-testing.md](docs/mutation-testing.md).

## Rules

- PHP 8.0 to 8.5, with only `ext-simplexml` and `ext-zip`. No syntax newer than 8.0 and no runtime packages.
- The public API only grows. CI compares it with `main` (Roave). A break waits for a major version and goes
  in `UPGRADING.md`.
- Input is hostile. Reads go through `ArchiveReader` with `ArchiveLimits`, and XML through `XmlLoader`, with no
  network or external entities. A change there needs a test with a malicious package.
- Diagnostic codes, exception classes and the JSON export are contracts: add, do not rename.
- eXeLearning 3 and 4 share the ODE 2.0 format. Keep apart the declared version and the inferred one
  (`getVersionInfo()`).
- Code, comments, docs, commits and pull requests in English. When public behavior changes, update the
  README, `docs/` and `CHANGELOG.md`.

Releases come from tags through `release.yml`. Publish only when asked.

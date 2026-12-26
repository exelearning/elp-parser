# Assets and package entries

## Referenced assets

```php
$parser->getAssets();
$parser->getAssetsDetailed();
$parser->getImages();
$parser->getAudioFiles();
$parser->getVideoFiles();
$parser->getDocuments();
```

References are resolved against actual archive entries. External URLs are not reported as package assets.

## Diagnostics

```php
$parser->getMissingAssets();
$parser->getBrokenReferences();
$parser->getOrphanAssets();
```

`getBrokenReferences()` marks each reference as `certain` or not. A path of the package (`{{context_path}}/`, `content/` or `resources/`) that is a value, an attribute or a `url()`, or any value of `src`, `href`, `poster` or `data`, is certain, and `validate()` reports it as the error `missing_asset`. Another text that looks like a file name may be just a name in a sentence: it gives the warning `possible_missing_asset` and is not in `getMissingAssets()`.

## Package manifest

```php
$manifest = $parser->getPackageManifest();
```

The manifest categorizes root files, theme files, shared libraries, iDevice runtime files, project resources and other files.

## Internal links

```php
$parser->getInternalLinks();
$parser->getBrokenInternalLinks();
```

Internal `exe-node:<pageId>` references are tracked with their page/iDevice origins.

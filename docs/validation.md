# Validation

Parsing is intentionally tolerant. Validation is explicit.

```php
$result = $parser->validate();

foreach ($result['errors'] as $error) {
    printf("ERROR %s: %s\n", $error['code'], $error['message']);
}

foreach ($result['warnings'] as $warning) {
    printf("WARN %s: %s\n", $warning['code'], $warning['message']);
}
```

Diagnostics cover package references, IDs, page hierarchy, ordering, internal `exe-node:` links, iDevice runtime availability, iDevice state decoding and expected v4 package files.

Two structural defects of `content.xml` projects are errors, as in eXeLearning's own validator:

- `missing_nav_structures`: the root has no `<odeNavStructures>` element (the DTD requires it; it may be empty). `$parser->hasNavigationStructure()` tells the same.
- `missing_page_id`: a page has no `<odePageId>`. eXeLearning 4.0.6 cannot import such a page. In a legacy `contentv3.xml` project it stays a warning.

## Schema validation

Schema validation is optional and uses only a caller-supplied trusted local XSD/DTD.

```php
use Exelearning\Validation\SchemaValidator;

$xsd = $parser->validateSchema('/trusted/ode.xsd');
$dtd = $parser->validateSchema(
    '/trusted/content.dtd',
    SchemaValidator::TYPE_DTD
);
```

Network loading remains disabled. Do not treat a DTD embedded in an untrusted package as a trusted schema.

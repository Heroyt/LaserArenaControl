---
name: lsr-orm
description: Use for LSR ORM models, configurable per-model logger providers, model configuration, primary keys, typed properties, column types and value conversion, querying, persistence, relations, owned locale-keyed content translations, serialization, validation, and model cache behavior.
---

# LSR ORM

## Read Before Editing

- Read the installed `vendor/lsr/orm/src/Model.php`, `ModelQuery.php`, `ModelRepository.php`, attributes, relations, and traits.
- Read the application's model base class if one exists. The framework requires `Lsr\Orm\Model`; an application-specific `BaseModel` is a local convention, not an LSR requirement.
- Read the migration entry for every affected table.
- Read serializer, object-validation, and cache configuration because ORM behavior composes those packages.
- Check `composer.lock` and installed package source before using version-sensitive APIs. `Translations`, `TranslationCollection` and `ModelQuery::withTranslations()` require `lsr/orm` **0.3.23+**; `ColumnType` and the dibi fallback for non-bindable write values require **0.4.1+**; older installations lack them. Skill updates do not install, publish or upgrade Composer packages.

## Model Shape

A minimal model is explicit about its table and primary key:

```php
use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Model;

#[PrimaryKey('id_article')]
final class Article extends Model
{
	public const string TABLE = 'articles';

	public string $title;
}
```

Rules:

- Extend the application's established model base when it adds required behavior; otherwise extend `Model` directly.
- Define `TABLE` explicitly. Do not assume table-name inference.
- Define `#[PrimaryKey(...)]` explicitly unless the inherited model already owns the mapping.
- Keep public typed properties aligned with database columns and nullability.
- Check the installed serializer/name-conversion behavior before relying on camelCase-to-snake_case mapping.
- Use `#[NoDB]` for runtime-only properties and `#[JsonExclude]` for values excluded from serialization when those installed attributes fit the requirement.
- Use object-validation attributes for invariants enforced by model persistence.

## Loading and Querying

```php
$article = Article::get($id);

$published = Article::query()
	->where('[published] = %i', 1)
	->orderBy('published_at')
	->desc()
	->get();
```

- `Model::get()` loads by primary key and participates in `ModelRepository` instance caching; handle `ModelNotFoundException` where absence is expected.
- `first()` returns a nullable model, `get()` returns models keyed by primary key, and `count()` returns a count.
- Use `cacheTags()` for additional application invalidation dependencies.
- Prefer DB facade DTO projections for reporting, aggregates, bulk reads, or screens that do not need model lifecycle behavior.

## Persistence

- Assign typed, validated properties and call the model persistence method used by the installed version (`save()`, `insert()`, or `update()` as appropriate).
- Read the installed `ModelSave` trait before relying on hook order or change detection.
- Coordinate multi-model invariants in an explicit DB transaction.
- Use timestamp traits only when the schema contains matching columns.
- Do not bypass model persistence with raw DB writes when validation, relations, hooks, instance caching, or cache clearing must run.
- `save()` writes plain scalar data with native PDO statements and lets dibi translate everything else. That fallback requires `lsr/orm` **0.4.1+**. On `0.4.0` and `0.3.x` the native path binds every value with `PDO::PARAM_*`, so a `Dibi\Expression` in a model property throws `Object of class Dibi\Expression could not be converted to string`, a `Dibi\Literal` is silently stored as a wrong value, and dibi key modifiers other than `%bin` are dropped - but only on dibi's generic PDO driver, so SQLite-driver test suites do not reveal it.

`Lsr\Core\Models\WithCacheClear` is an optional application base-model trait supplied by `lsr/core`. If the application uses it, preserve its table, query, instance, and relation tag contract. It is not automatically applied to every `Lsr\Orm\Model`.

## Column Types (0.4.1+)

Declare a column type when a column's storage format differs from the property's PHP type: a value object, a JSON document, an encrypted payload or a spatial geometry. Confirm the installed `vendor/lsr/orm/src/Attributes/ColumnType.php` exists before using it; `0.4.0` and older lack the attribute and the conversion hooks, and a skill update neither installs nor publishes a release.

```php
use Attribute;
use Dibi\Expression;
use Lsr\Orm\Attributes\ColumnType;
use Lsr\Orm\Model;

#[Attribute(Attribute::TARGET_PROPERTY)]
readonly class PointType extends ColumnType
{
	public function __construct(public int $srid = 4326) {}

	public function toDatabase(mixed $value, Model $model) : mixed {
		assert($value === null || $value instanceof Point);
		return $value === null
			? null
			: new Expression('ST_GeomFromText(%s, %i)', $value->toWkt(), $this->srid);
	}

	public function fromDatabase(mixed $value, Model $model) : mixed {
		return is_string($value) ? Point::fromWkt($value) : null;
	}
}
```

The property then declares the type instead of holding a driver value: `#[PointType(srid: 4326)] public ?Point $position = null;`.

Rules:

- `ColumnType` is abstract and is not itself an attribute. Every concrete type is `readonly` and carries `#[Attribute(Attribute::TARGET_PROPERTY)]`. One type class is reusable on any number of properties and models; keep it stateless, because the instance is resolved once per model class/property and cached in `ModelRepository::$columnTypes`.
- A property may declare at most one column type; a second one throws `RuntimeException` while generating model metadata. Column types are part of the generated config, so regenerate it (`orm:cache:clean`, or remove `TMP_DIR/models`) after adding or removing one.
- The type owns the whole conversion of its column. Built-in enum, date-time, scalar-cast and the `array`/`object` skip do not run, so `array` and `object` properties become persistable and the property may hold any PHP value. Both directions also receive `null`; the type decides what a missing value means, and `fromDatabase()` must return a value assignable to the declared property type.
- `#[Transform]` attributes still run, always on the PHP-side value: on save before `toDatabase()`, on load after `fromDatabase()`.
- `toDatabase()` returning `null` or a scalar is bound as a query parameter. Returning a `Dibi\Expression`/`Dibi\Literal` converts the value in SQL instead - `new Expression('ST_GeomFromText(%s, %i)', $wkt, 4326)`, `new Expression('%bin', $binary)`, `new Literal('now()')` - and routes that write through dibi.
- There is no read-side SQL wrapper: model queries select `*` and models hydrate from rows produced by arbitrary queries, so `fromDatabase()` receives the column exactly as the driver returns it. When the stored form is unreadable in PHP (a geometry returned as WKB), parse that representation in the type or keep the readable copy in companion columns.
- Prefer a column type over assigning driver-specific values to a `mixed` property. A raw `Dibi\Expression` in a property writes correctly on 0.4.1+, but it carries no load-side conversion, no type safety and no reusable contract.

## Relations

Installed relation attributes live under `Lsr\Orm\Attributes\Relations`:

- `ManyToOne`
- `OneToOne`
- `OneToMany`
- `ManyToMany`
- `Translations` (opt-in owned content relation, since 0.3.23; see below)

Read each constructor in the installed package before writing positional arguments. Keep relation property types, local/foreign keys, through-table schema, and migration foreign keys aligned.

Use relations when they are part of the model's lifecycle interface. For large read-only graphs, prefer a typed projection rather than hydrating many models.

### Relation Loading and N+1 (0.4.3+)

Lazy relations load on first access, one query per model (N+1). Three opt-in tools batch them; confirm the installed package is `lsr/orm` **0.4.3+** (`vendor/lsr/orm/src/EagerLoader.php`, `LazyBatch.php`, `RelationLoader.php`), and without them behaviour is unchanged.

- **`ModelQuery::with(string ...$paths)`**: eager load with nested dotted paths, one `IN (...)` query per relation and level, for `get()` and `first()`, independent of the global switch. Prefer it where the needed relations are known: `Game::query()->with('arena', 'players.user')->get()`. Relations that are already loaded are kept; a path that is not a relation throws `InvalidArgumentException`.
- **Automatic batching**: off by default. Enable globally with the ORM DI option `lazyBatching: true` (`ModelRepository::setLazyBatching(true)`) and/or per relation with `batch: true` on `ManyToOne`/`OneToOne`/`OneToMany`/`ManyToMany` (`batch: false` opts a relation out when the global switch is on; `null` follows the switch). The first lazy relation initialized on a model from one `get()` (more than one row) loads that relation for the whole set; chunks are 500 models; the batch holds models weakly. Prefer `with()` for deterministic query counts; use batching to fix legacy N+1 without touching call sites, and remember it loads for models that may not use the relation.
- **Factory hooks**: relations with `factoryMethod` or a target with `#[Factory]` cannot be merged into one query and load per model unless the opt-in contract exists: `Lsr\Orm\Interfaces\BatchFactoryInterface` (`getByIds(array $ids, array $options = []): array`, keyed by id, on the factory class for to-one targets) or `Lsr\Orm\Interfaces\BatchRelationLoader` (`public static function loadMany(string $property, array $parents): ?array` on the model, value per parent id, `null` for an unhandled property). Missing entries fall back to per-model loading. Both `with()` and batching use them.
- **Detector**: `ModelRepository::preventLazyLoading(bool $prevent = true, ?callable $handler = null)` throws `LazyLoadingViolationException` (or calls the handler with the model and property) when a lazy relation would run its own query outside a batch or `with()`. Enable it in dev/test bootstraps only; a to-one target already in the identity map does not count.
- Batch queries carry the per-model cache tags plus `<table>/<id>/relations` for every parent in the chunk (and `<table>/<id>` per to-one target), so tag invalidation keeps working but refreshes the whole chunk. The per-relation `batch` argument lives in the generated model config: clear it after upgrading from 0.4.2.


## Owned Locale-Keyed Content (0.3.23+)

Use this relation for database-backed, administrator/user-authored multilingual content. UI source copy and gettext catalogs remain separate: follow [localization](../lsr-localization/SKILL.md) and, when installed, [text-catalog](../lsr-text-catalog/SKILL.md). Do not add an ambient locale dependency to models or assume the application has a translatable base class.

Before adapting the example, read the installed package's `vendor/lsr/orm/README.md` and its `src/Attributes/Relations/Translations.php`, `src/TranslationCollection.php`, `src/ModelQuery.php` and generated relation metadata. Those installed files, not a remote `master` branch, define the available contract. If they lack this feature, upgrade to a published release providing it or explicitly configure a local Composer path repository for development; do not assume this skill update makes 0.3.23 available from the package repository.

```php
use Lsr\Orm\Attributes\PrimaryKey;
use Lsr\Orm\Attributes\Relations\ManyToOne;
use Lsr\Orm\Attributes\Relations\Translations;
use Lsr\Orm\Model;
use Lsr\Orm\TranslationCollection;

#[PrimaryKey('id_product')]
final class Product extends Model
{
	public const string TABLE = 'products';

	public string $sku;

	/** @var TranslationCollection<ProductTranslation> */
	#[Translations(class: ProductTranslation::class, mappedBy: 'product', localeProperty: 'locale')]
	public TranslationCollection $translations;
}

#[PrimaryKey('id_product_translation')]
final class ProductTranslation extends Model
{
	public const string TABLE = 'product_translations';

	#[ManyToOne(foreignKey: 'id_product', localKey: 'product_id')]
	public Product $product;

	public string $locale;
	public string $title;
	public ?string $description = null;
}
```

### Declaration and Schema Contract

- Both are ordinary `Model` subclasses. The collection is public and non-null, annotated with its child type; the ORM initializes it. Do not combine it with `OneToMany` or manually replace it with a generic collection.
- `class` names the child; `mappedBy` names the child's public non-null `ManyToOne` **property**, not its database FK; `localeProperty` names a public non-null `string` property. All content fields are ordinary typed properties.
- Use an instantiable child. The collection and child parent/locale keys must be writable, non-static, non-virtual properties without PHP hooks. Child keys cannot be `NoDB` or transformed. The parent key needs exactly one `ManyToOne` referencing the parent's primary key without a factory; an explicit relation `class` must match its property type. Unsupported declarations throw `InvalidArgumentException` during metadata generation.
- Application migrations own both tables, an integer surrogate PK on the child, non-null FK and locale columns, `UNIQUE (product_id, locale)`, and an enforced FK to `products.id_product` with `ON DELETE CASCADE`. The attribute neither creates nor verifies database constraints. Follow [DB migrations](../lsr-db-migrations/SKILL.md); enable FK enforcement when testing SQLite.
- Locale keys have no ORM normalization, trimming, case folding, underscore/hyphen conversion or implicit current locale. Choose a canonical representation at the application boundary; SQL equality and the unique index must match exact in-memory keys. Check case-sensitive/binary collation and engine padding/whitespace semantics. Do not allow SQL to equate keys that the collection distinguishes.
- Store source/default-language content in the same translation table as every other locale. Supported languages, negotiation, fallback order and editing authorization are application policy.
- Regenerate model metadata after declarations change. Old generated configs without translations remain compatible, but do not discover a new relation automatically. Ordinary relations retain their existing behavior.

### Exact Writes, Whole-Row Fallback Reads

```php
$product = Product::get($id); // The parent must already be persisted.
$exact = $product->translations->find('fr-FR'); // Exact row or null.
$display = $product->translations->resolve(['fr-FR', 'en-GB']); // Whole row or null.

$editable = $exact ?? $product->translations->create('fr-FR');
$editable->title = 'Titre';
$editable->description = null;
if (!$editable->save()) {
	throw new RuntimeException('Could not save product translation.');
}
```

- `find(string $locale): ?T` returns only an exact persisted row, or `null`; an unsaved parent has no persisted translations.
- `resolve(array $locales): ?T` chooses the first existing whole row in order; an empty list/no match returns `null`. A present row's null/empty content is not replaced from another locale.
- A resolved row is the actual writable model with its actual locale. Never use fallback resolution as an editing target for a requested locale: that would overwrite the fallback language. Use exact `find()` and, when absent, `create()`.
- `create(string $locale): T` assigns parent and locale on an unsaved child. It does not persist or reserve it; retain the draft and fill required fields. Parent `save()` never saves translations, including edited loaded rows, and generic relation synchronization never detaches children or nulls their parent FK.
- Empty/whitespace-only locale arguments throw `InvalidArgumentException`; nonblank keys are preserved exactly, including surrounding whitespace, and locale lists must contain strings. `create()` throws `LogicException` for an unsaved parent or already persisted locale. Handle these separately from normal validation/write failure at the application boundary.
- Save the parent successfully before creating children; explicitly save/delete each child and check boolean results. Validation can throw `Lsr\ObjectValidation\Exceptions\ValidationException`; persistence follows the installed ORM/driver error contract. A concurrent duplicate can still fail at the unique constraint: lookup then create is not an atomic upsert.
- Parent deletion relies on the database cascade and invalidates owned child state; the database does not run PHP child delete hooks. This feature does not redesign existing `save()` transactions. Inspect rollback/error behavior before coordinating a multi-row write.

### Batch Loading, Output and Lifecycle

```php
$products = Product::query()
	->withTranslations(['fr-FR'])
	->withTranslations(['en-GB'])
	->get();

foreach ($products as $product) {
	$display = $product->translations->resolve(['fr-FR', 'en-GB']);
	// Project selected fields and $display->locale into the application's DTO.
}
```

- `withTranslations(array $locales, string $property = 'translations'): static` batches requested children for `get()`/`first()` parents and remembers missing rows. Repeated calls for a property merge locales. One child query runs per bounded batch/relation (currently 200 parent IDs and 100 locales), not necessarily one for the entire result. It does not filter parents or choose fallback order; `count()` is unchanged.
- The property need not be named `translations`: a declaration named `localizedContent` uses `->withTranslations(['en-GB'], property: 'localizedContent')`. An unknown/non-translation property throws `InvalidArgumentException`. Other locales remain available through on-demand lookup.
- `Model::jsonSerialize()` omits translation relations by default even after preload. Explicitly project the selected content and actual locale into DTOs; do not expose all rows accidentally or assume another serializer shares this behavior.
- Exact and batched translation reads bypass persistent DB query caches (`fetchAll(cache: false)`); collections cache hits/misses only in process memory. Child ORM insert/update/delete invalidates lookup state, including misses; moving a persisted child to another parent/locale invalidates both old and new lookups. Parent deletion invalidates owned child state.
- `ModelRepository::clearInstances()` clears translation lookup caches even in externally retained collections, but does not refresh the fields of retained child objects. Clear at request/job boundaries and refetch rather than retaining models across lifecycles.
- Raw/bulk SQL and external writers bypass ORM mutation invalidation. Explicitly clear in-process instance/translation state and refetch; no cross-process freshness is promised. Separately cached ordinary `Model::query()` results keep their existing application invalidation contract. Preloaded parent queries respect normal `get()`/`first()` caching; child reads always bypass DB caching.

## Per-Model Logging

The configurable model logger provider is available since **`lsr/orm` 0.3.25**. Check the installed version, `ModelRepository`, `Logging/ModelLoggerProviderInterface.php`, and `OrmExtension` before using it. The storage-aware implementation requires `lsr/logging:^0.3.2`; stacks and OTEL record identity require the newer logging/OTEL versions documented in [lsr-logging](../lsr-logging/SKILL.md).

```neon
# Add to an already registered ORM extension and logging storage graph.
orm:
    logging:
        storage: @logging.storages.stack
        directory: '%constants.appDir%logs/models'
```

The extension exposes `<extension>.loggerProvider` and installs it into `ModelRepository` during container initialization. Initialize the container before acquiring model loggers. Without configuration or DI, models retain the existing per-table daily files under `LOG_DIR . 'models/'`; an unrelated globally autowired logger does not override them.

- Published 0.3.25 uses `Lsr\Orm\Logging\ModelLoggerProviderInterface::getLogger(string $modelClass): Lsr\Logging\Logger`, with a `class-string<Model>` input. **0.4** widens that return, the model/repository getters and protected property to `Psr\Log\LoggerInterface`. Existing concrete providers remain covariant; generic PSR providers must not be installed against 0.3.25.
- `LsrModelLoggerProvider` creates model-specific loggers. A selected base storage/stack is shared while model identity is retained; shared storage does not imply separate physical files. Configured storage records carry `lsr.orm.model` and `lsr.orm.table` context, while default legacy record content stays unchanged.
- Use `orm.logging.provider: @applicationModelLoggerProvider` for custom routing, including an existing shared logger. Version 0.3.25 requires a concrete LSR result; 0.4 accepts any PSR logger and returns the exact object without wrapping or injecting model context. Do not combine a custom provider with `storage` or `directory`; those configure the built-in provider.
- The repository owns its per-model-class cache. Keep provider selection stable during normal request/job processing; clearing model instances is separate from clearing logger selections. Already acquired model logger references retain their existing lifetime, so do not change provider policy after handing models/loggers to consumers and expect those references to be rewritten.
- Model loggers are created dynamically, not as individual DI definitions. OTEL `autoWire` does not discover them. Put `@otel.logging.storage` explicitly in the selected base stack, with destination-specific filters as required.
- Internal model error reporting uses PSR-3 error/debug calls while preserving legacy records. It does not remove the application's helper methods or merge DB and ORM reports of the same failure.
- Before adopting 0.4, remove or widen inherited protected logger redeclarations to exactly `LoggerInterface`, and migrate `exception()` / `logDb()` calls through model getters. Those helpers remain on concrete LSR loggers, not the generic model contract. Preserve the old error/debug records rather than silently dropping helper calls or merging records; the package README contains the migration example.

Verify per-model output, shared storage identity, custom provider selection, logger cache clearing, normal container initialization and explicit OTEL export. No model instances, request objects or mutable tenant state should be captured in a long-lived provider.

## Long-Running Workers

`ModelRepository` keeps static instance state. Current LSR RoadRunner HTTP and jobs workers clear it before each request/task. Any custom long-running worker must provide the same request/job isolation or prove that it never uses the ORM.

Never store a loaded model in a singleton expecting it to remain fresh across requests or jobs.

## Verification

- Cover load, missing-row, insert/update/delete, validation failure, and relation behavior affected by the change.
- Verify serialization for dates, enums, exclusions, aliases, and relation collections when exposed externally.
- Run the migration update/fresh-install checks against disposable databases when schema changed.
- For owned translations, cover exact misses, whole-row fallback with null fields, explicit child saves, duplicate-locale constraints, moves between parents/locales, missing-result invalidation, batch loading, serialization exclusion, cascade deletion and request/job cache isolation.
- For column types, cover the round trip in both directions including `null`, the SQL-conversion form when one is used, and regenerated model metadata. Exercise the write on the driver the application actually deploys: a SQLite-driver suite never enters the native PDO write path that historically broke expression values.
- Run package/application static analysis and the smallest relevant test suite.
- For relation batching, assert query counts (not just data) with batching off, on, and per relation, and compare the data with the unbatched result; cover nested `with()`, `first()` with `with()`, to-one, one-to-many, many-to-many, factory relations with and without the hook, `preventLazyLoading()`, and cache-tag invalidation of batch-loaded relations.

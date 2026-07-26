# wpify/model — domain context

Ubiquitous language for this library. Documentation, code, issues, and agent output must use these terms exactly as defined; don't drift to synonyms.

## The rule

**Models hold the data, repositories talk to WordPress, the Manager wires them together.**

## Glossary

- **model** — a data class extending `Wpify\Model\Model` that holds one entity's data (one post, one term, one table row). Public typed properties, resolved lazily on first read. Models never query WordPress themselves.
- **repository** — a class extending `Wpify\Model\Repository` that reads and writes models: `get()`, `find()`, `create()`, `save()`, `delete()`. All WordPress/WooCommerce I/O lives in repositories.
- **the Manager** — `Wpify\Model\Manager`, the registry that maps each model class to its repository. Registers the 18 built-in repositories in its constructor; custom repositories are added via constructor arguments or `register_repository()`. Always written "the Manager".
- **source object** — the underlying WordPress/WooCommerce object a model wraps (`WP_Post`, `WP_Term`, `WP_User`, `WP_Comment`, `WP_Site`, `WC_Product`, `WC_Order`, or a table row object). Accessed via `$model->source()`.
- **source attribute** — a PHP attribute implementing `SourceAttributeInterface` placed on a model property to declare where its value comes from: `#[SourceObject]`, `#[Meta]`, `#[AccessorObject]`, `#[AliasOf]`, `#[Column]`, and the relation attributes.
- **property resolution** — the lazy `__get` flow: cached value → `get_{prop}()` accessor → source attribute → type coercion → cache. Specified in `docs/concepts/property-resolution.md`.
- **relation attribute** — a source attribute that resolves other models (e.g. `#[PostTermsRelation]`, `#[ManyToOneRelation]`, `#[ChildPostsRelation]`). All are read-only views except `#[PostTermRelation]`/`#[PostTermsRelation]`, which persist through `PostRepository::save()`.
- **built-in models** — the model/repository pairs shipped with the library (Post, Page, Attachment, Category, PostTag, Term, User, Comment, Site, Menu, MenuItem, Product, ProductCat, Order and order items). Not "core models".
- **custom table model** — a model whose properties carry `#[Column]` attributes, served by a repository extending `CustomTableRepository`, stored in a dedicated database table. Not "database model".
- **accessor method** — the `get_{prop}` / `set_{prop}` / `persist_{prop}` naming conventions on models: computed reads, write normalization, and custom save behavior respectively.

## Pointers

- Architecture decisions: `docs/adr/`
- User documentation: `docs/` (index in `docs/README.md`, agent index in `llms.txt`)
- Docs↔source mapping for keeping docs in sync: `docs/agents/docs-map.md`

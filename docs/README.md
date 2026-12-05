# wpify/model documentation

Object-oriented access to WordPress data: typed models, repositories, one Manager.

**Models hold the data, repositories talk to WordPress, the Manager wires them together.**

## Where do you want to go?

**I'm evaluating the library** → read the [architecture concept](concepts/architecture.md) and skim the [quickstart](getting-started/quickstart.md).

**I'm starting from zero** → [Installation](getting-started/installation.md), then the [quickstart](getting-started/quickstart.md). First success takes about five minutes.

**I want a model for my custom post type / taxonomy / table** → the three flagship guides: [custom post types](guides/custom-post-types.md), [custom taxonomies](guides/custom-taxonomies.md), [custom tables](guides/custom-tables.md).

**I need to look something up** → the [reference](#reference) section below, or the flat index in [`llms.txt`](../llms.txt).

**Something's broken** → [Troubleshooting](guides/troubleshooting.md).

## Getting started

| Page | What you'll do |
| --- | --- |
| [Installation](getting-started/installation.md) | Install via Composer and bootstrap the Manager in a plugin |
| [Quickstart](getting-started/quickstart.md) | Run the full CRUD loop on posts, then define your first custom model |

## Concepts

| Page | What it explains |
| --- | --- |
| [Architecture](concepts/architecture.md) | The Model/Repository/Manager split and how the pieces talk |
| [Property resolution](concepts/property-resolution.md) | How lazy properties resolve: cache → accessor → source attribute → coercion |
| [Persistence](concepts/persistence.md) | What `create()`, `save()`, and `delete()` actually do, per model family |

## Guides

| Page | Task |
| --- | --- |
| [Custom post types](guides/custom-post-types.md) | Model + repository for a custom post type (the canonical extension example) |
| [Custom taxonomies](guides/custom-taxonomies.md) | Term model + repository for a custom taxonomy |
| [Meta fields](guides/meta-fields.md) | Map properties to post/term/user/comment meta with `#[Meta]` |
| [Model properties](guides/model-properties.md) | Computed props, setters, custom persistence, read-only props, aliases |
| [Relations](guides/relations.md) | Link models to other models with relation attributes |
| [Querying](guides/querying.md) | `get()`, `find()`, finders, and pagination across model families |
| [Custom tables](guides/custom-tables.md) | Dedicated database tables with `#[Column]`, auto-migrations, and the where-array syntax |
| [WooCommerce](guides/woocommerce.md) | Product, order, and order item models *(requires WooCommerce)* |
| [Menus](guides/menus.md) | Navigation menus and nested menu item trees |
| [Multisite](guides/multisite.md) | Site models *(requires multisite)* |
| [Troubleshooting](guides/troubleshooting.md) | Error messages mapped to causes and fixes |

## Reference

| Page | Covers |
| --- | --- |
| [Manager](reference/manager.md) | Registration and repository lookup |
| [Model](reference/model.md) | The abstract base every model extends |
| [Repository](reference/repository.md) | The shared repository contract and type coercion |
| [Attributes](reference/attributes.md) | All 17 property attributes |
| [CustomTableRepository](reference/custom-table-repository.md) | Custom table CRUD, migrations, query grammar |
| [Transactions](reference/transactions.md) | Atomic custom-table writes, nesting and rollback limits |
| [Post models](reference/models/post.md) | Post, Page, Attachment |
| [Term models](reference/models/term.md) | Term, Category, PostTag |
| [User model](reference/models/user.md) | User |
| [Comment model](reference/models/comment.md) | Comment |
| [Site model](reference/models/site.md) | Site *(multisite)* |
| [Menu models](reference/models/menu.md) | Menu, MenuItem |
| [Product models](reference/models/product.md) | Product, ProductCat *(WooCommerce)* |
| [Order models](reference/models/order.md) | Order and order items *(WooCommerce)* |

## For AI agents

Start from [`llms.txt`](../llms.txt) at the repo root — a flat annotated index of every page. Use the terminology defined in [`CONTEXT.md`](../CONTEXT.md). Pages are self-contained; code blocks are complete and copy-paste-runnable.

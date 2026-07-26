# The Manager

`Wpify\Model\Manager` is the registry that wires model classes to their repositories: models hold the data, repositories talk to WordPress, the Manager wires them together. Every model resolves its repository (and its relations' repositories) through the Manager, so you create one shared instance early in your plugin and pass it around.

## Constructor

```php
public function __construct( ...$dependencies )
```

The constructor is variadic: it first instantiates and registers the 18 built-in repositories (see the table below), then registers every argument that implements `RepositoryInterface`. Constructing a Manager makes no database or WordPress calls — repositories hold no state until used.

```php
use Wpify\Model\Manager;

$manager = new Manager(); // result: Manager with the 18 built-in repositories registered
```

To use custom models, pass their repositories as constructor arguments — because they register after the defaults, a custom repository whose `model()` returns a built-in model class overrides the default mapping for that model.

```php
use Wpify\Model\Manager;

$manager = new Manager( new BookRepository(), new GenreRepository() ); // result: Manager with 18 built-in + 2 custom repositories
```

> [!NOTE]
> Arguments that do not implement `RepositoryInterface` are silently ignored. This is convenient when a DI container sprays dependencies into the constructor, but it also means a typo'd argument (say, a model instance instead of a repository) fails without any error — the repository simply never gets registered.

### Built-in repositories

These 18 repositories are registered by the constructor, each keyed both by its own class name and by the model class its `model()` method returns. All classes live in the `Wpify\Model` namespace.

| Repository | Model class | Requires |
|---|---|---|
| `AttachmentRepository` | [`Attachment`](models/post.md) | — |
| `CategoryRepository` | [`Category`](models/term.md) | — |
| `CommentRepository` | [`Comment`](models/comment.md) | — |
| `MenuItemRepository` | [`MenuItem`](models/menu.md) | — |
| `MenuRepository` | [`Menu`](models/menu.md) | — |
| `OrderRepository` | [`Order`](models/order.md) | WooCommerce |
| `OrderItemRepository` | [`OrderItem`](models/order.md) | WooCommerce |
| `OrderItemLineRepository` | [`OrderItemLine`](models/order.md) | WooCommerce |
| `OrderItemShippingRepository` | [`OrderItemShipping`](models/order.md) | WooCommerce |
| `OrderItemFeeRepository` | [`OrderItemFee`](models/order.md) | WooCommerce |
| `PageRepository` | [`Page`](models/post.md) | — |
| `PostRepository` | [`Post`](models/post.md) | — |
| `PostTagRepository` | [`PostTag`](models/term.md) | — |
| `ProductRepository` | [`Product`](models/product.md) | WooCommerce |
| `ProductCatRepository` | [`ProductCat`](models/product.md) | WooCommerce |
| `SiteRepository` | [`Site`](models/site.md) | Multisite |
| `TermRepository` | [`Term`](models/term.md) | — |
| `UserRepository` | [`User`](models/user.md) | — |

> [!IMPORTANT]
> Requires WooCommerce / multisite: the flagged repositories are registered unconditionally — instantiation is harmless — but *using* them requires WooCommerce (respectively multisite) to be active. Without it, the first repository call fails with a PHP fatal error (e.g. `Call to undefined function wc_get_product()`), not a catchable library exception. See the [WooCommerce guide](../guides/woocommerce.md) and the [multisite guide](../guides/multisite.md).

`CustomTableRepository` is **not** auto-registered — pass a configured instance to the constructor or `register_repository()` yourself. See the [CustomTableRepository reference](custom-table-repository.md).

## register_repository()

```php
public function register_repository( RepositoryInterface $repository ): void
```

Registers a repository after the Manager has been constructed — the equivalent of passing it as a constructor argument. The Manager injects itself into the repository via `$repository->manager( $this )`, then indexes the repository under both its own class name and the model class returned by `$repository->model()`.

```php
use Wpify\Model\Manager;

$manager = new Manager();
$manager->register_repository( new BookRepository() );

echo get_class( $manager->get_repository( BookRepository::class ) ); // result: BookRepository
```

> [!NOTE]
> One repository per model class, last registration wins. Registering a second repository whose `model()` returns the same model class replaces the model mapping (the previous repository stays reachable via `get_repository()`). This is also how you override a built-in: register your own repository whose `model()` returns e.g. `Wpify\Model\Post::class`.

## get_repository()

```php
public function get_repository( string $repository_class )
```

Looks up a registered repository by its **repository** class name and returns it (no return type is declared; the docblock templates it, so IDEs infer the concrete class from the `::class` argument). Use it whenever you need a repository and you know which class you want.

```php
use Wpify\Model\Manager;
use Wpify\Model\PostRepository;

$manager = new Manager();
$posts   = $manager->get_repository( PostRepository::class );

echo $posts->get( 1 )->title; // result: Hello world!
```

At the WordPress layer, `$posts->get( 1 )` loads the post via `get_post()` — the Manager itself never touches the database.

> [!WARNING]
> If the class was never registered, `get_repository()` lazily does `new $repository_class( $this )` and caches the instance — **without** calling `register_repository()`. The base `Repository` has no constructor, so the Manager is never injected: the instance throws `RepositoryNotInitialized` the moment it needs its Manager, and models cannot find it via `get_model_repository()`. Always register custom repositories first, via constructor arguments or `register_repository()`, and treat `get_repository()` purely as a lookup.

## get_model_repository()

```php
public function get_model_repository( string $model ): RepositoryInterface
```

Returns the repository responsible for the given **model** class — the lookup every model performs internally in its constructor and that relation attributes use to load related models. The match is an exact string comparison with no inheritance walking, so a model subclass (e.g. `Book extends Post`) needs its own registered repository.

```php
use Wpify\Model\Manager;
use Wpify\Model\Post;

$manager = new Manager();

echo get_class( $manager->get_model_repository( Post::class ) ); // result: Wpify\Model\PostRepository
```

When no repository is registered for the class, it throws `RepositoryNotFoundException` with the message ``Repository for model `X` not found.`` — see [troubleshooting](../guides/troubleshooting.md).

> [!NOTE]
> The two getters take different arguments: `get_repository()` takes a **repository** class (`BookRepository::class`), `get_model_repository()` takes a **model** class (`Book::class`). Swapping them is a common mistake — a repository class passed to `get_model_repository()` throws `RepositoryNotFoundException`, and a model class passed to `get_repository()` does not fail at all: the lazy instantiation above happily constructs the model (the Manager is accepted as its first constructor argument), caches it, and returns a **model** instance where you expected a repository. The first repository method you then call on it fails.

## get_repositories()

```php
public function get_repositories(): array
```

Returns all registered repositories as an array keyed by repository class name — useful for debugging what a given Manager instance knows about.

```php
use Wpify\Model\Manager;

$manager = new Manager();

echo count( $manager->get_repositories() ); // result: 18
```

## Related

- [Repository reference](repository.md) — the shared repository contract (`model()`, `create()`, property resolution, coercion)
- [Model reference](model.md) — the abstract model API and why models require a registered repository
- [Installation](../getting-started/installation.md) — bootstrapping one shared Manager in a plugin
- [Custom post types guide](../guides/custom-post-types.md) — writing and registering `BookRepository`
- [CustomTableRepository reference](custom-table-repository.md) — the one repository you register yourself
- [Troubleshooting](../guides/troubleshooting.md) — `RepositoryNotFoundException`, `RepositoryNotInitialized` and friends

[![PHP Composer](https://github.com/chamber-orchestra/form-bundle/actions/workflows/php.yml/badge.svg)](https://github.com/chamber-orchestra/form-bundle/actions/workflows/php.yml)
[![Latest Stable Version](https://poser.pugx.org/chamber-orchestra/form-bundle/v)](https://packagist.org/packages/chamber-orchestra/form-bundle)
[![License](https://poser.pugx.org/chamber-orchestra/form-bundle/license)](https://packagist.org/packages/chamber-orchestra/form-bundle)
![PHP 8.5](https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white)
![Symfony 8](https://img.shields.io/badge/Symfony-8-000000?logo=symfony&logoColor=white)
![PHPStan Max](https://img.shields.io/badge/PHPStan-max-brightgreen?logo=php&logoColor=white)
![PHP-CS-Fixer](https://img.shields.io/badge/PHP--CS--Fixer-✓-brightgreen?logo=php&logoColor=white)
![Code Style: PER-CS & Symfony](https://img.shields.io/badge/Code%20Style-PER--CS%20%26%20Symfony-blue?logo=symfony&logoColor=white)

# ChamberOrchestra Form Bundle

A Symfony 8 bundle that simplifies JSON-first form handling for REST APIs. It provides controller traits for the submit/validate/response flow, specialized API form types with CSRF disabled, reusable data transformers, Doctrine-backed uniqueness validation, and structured error responses following [RFC 9457 (Problem Details for HTTP APIs)](https://www.rfc-editor.org/rfc/rfc9457).

## 8.2.5 — Validated API input

Use `#[ApiPayload]` and `#[ApiQuery]` to validate JSON and query DTOs without building a form tree. Use `handleApiForm()` for Symfony Form events, dynamic fields, transformers, uploads and partial PATCH updates. Existing `handleApiCall()` remains available.

DTO validation returns HTTP 422 problem details. DTOs do not apply form trimming or CSRF checks. Enforce authorization and cookie-based CSRF protection in the application. See OpenApiDocBundle 8.2.5 for automatic input documentation.

[Changes since v8.2.4](https://github.com/chamber-orchestra/form-bundle/compare/v8.2.4...v8.2.5)

## Features

- **Controller traits** (`FormTrait`, `ApiFormTrait`) for submit/validate/response flow with null-safe request handling
- **JSON payload handling** for mutation requests with automatic merging of uploaded files
- **API form base types** (`QueryForm`, `MutationForm`) with CSRF disabled and empty block prefixes for clean JSON payloads
- **Custom form types**: `BooleanType`, `TimestampType`, `HiddenEntityType` with secure query builder parameterization
- **Data transformers** for booleans, Unix timestamps, comma-separated arrays, and JSON strings
- **RFC 9457 problem details** via `ValidationFailedView` with structured violations for consistent API error responses
- **Translatable error normalizer** (`ProblemNormalizer`) for localized exception messages in problem detail responses
- **`UniqueField` validation constraint** for Doctrine repositories with multi-field checks, closure-based exclusions, and custom normalizers
- **`TelExtension`** to strip non-digit characters from phone number input
- **`CollectionUtils`** for syncing Doctrine collections. A single index tracks objects by identity and distinguishes integers, strings, booleans and null. For a plain `ArrayCollection` target, the synchronizer reads the backing array directly. Subclasses and generators keep their iteration order. Plain `ArrayCollection` sources remove obsolete values by key. Custom and persistent collections keep their removal hooks. Retained keys and order are preserved.

## Requirements

- PHP ^8.5
- Symfony 8.2 components (framework-bundle, form, validator, config, dependency-injection, runtime, translation, clock)
- Doctrine ORM 3.8
- [chamber-orchestra/view-bundle](https://github.com/chamber-orchestra/view-bundle) 8.2

## Installation

```bash
composer require 'chamber-orchestra/form-bundle:8.2.5'
```

Enable the bundle in `config/bundles.php`:

```php
return [
    // ...
    ChamberOrchestra\FormBundle\ChamberOrchestraFormBundle::class => ['all' => true],
];
```

## Usage

### Choosing an API input mode

Use **Symfony Form** when a request depends on Form events, dynamic fields, transformers, uploads, CSRF tokens or partial updates. `ApiFormTrait::handleApiCall()` already skips `createView()` and Twig. Its companion `handleApiForm()` creates a fresh form with initial data and options, then submits through the same path.

```php
// Inside an AbstractController using ApiFormTrait, on a PATCH route
return $this->handleApiForm(
    UpdateProductForm::class,
    fn (UpdateProductData $data) => $this->products->update($data),
    data: $existingData,
    options: ['method' => 'PATCH'],
);
```

Use a `MutationForm` subclass here. Omitted PATCH fields keep their current values. Supply options in application code only. The underlying form keeps its configured CSRF policy and runs the normal Symfony lifecycle, including `POST_VALIDATE` when validation is enabled. Place expensive, purely visual work in `buildView()` or `finishView()`. View transformers still participate in converting submitted data.

Use **DTO mapping** for simple JSON commands and query filters with Symfony Serializer and Validator enabled. Only the parameters marked with the bundle attributes opt in. The controller receives validated objects without building a Form tree.

```php
use ChamberOrchestra\FormBundle\Attribute\ApiPayload;
use ChamberOrchestra\FormBundle\Attribute\ApiQuery;
use ChamberOrchestra\OpenApiDocBundle\Attribute\Operation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateProduct
{
    public function __construct(#[Assert\NotBlank] public string $name) {}
}

final readonly class ProductFilter
{
    public function __construct(#[Assert\Positive] public int $page = 1) {}
}

final readonly class CreateProductResult
{
    public function __construct(public string $name, public int $page) {}
}

#[Operation(responses: [200 => CreateProductResult::class])]
#[Route('/products', methods: ['POST'])]
final class CreateProductAction
{
    public function __invoke(
        #[ApiPayload] CreateProduct $input,
        #[ApiQuery] ProductFilter $filter,
    ): JsonResponse {
        return new JsonResponse(['data' => new CreateProductResult($input->name, $filter->page)]);
    }
}
```

Send `POST /products?page=2` with `Content-Type: application/json` and `{"name":"Piano"}`. For a scoped query such as `?filter[page]=2&sort=name`, use `#[ApiQuery(key: 'filter')]`. Strict field checks then apply inside `filter`. Both attributes support `serializationContext` and `validationGroups` and extend Symfony's mapped input attributes for OpenAPI discovery.

- `ApiPayload` requires one JSON object. Empty, malformed or non-object bodies yield **400**, bodies over a configured positive `post_max_size` yield **413**, and unsupported media types yield **415**. JSON and structured `+json` media types are supported.
- Unknown fields, incompatible types and constraint violations return **422** through `ValidationFailedView` and `ViolationView`. Nested paths use `item.name` and IDs use `item_name`. The DTO adapter leaves `parameters` empty to avoid copying input values. Standard Symfony mapping attributes retain native error handling.
- DTO input has no Form events, automatic form trimming, file merging, entity lookups or Form CSRF checks. Use dedicated input classes and authorize writes separately. For cookie authentication enforce CSRF independently or use a CSRF-protected form.
- An omitted DTO field follows Serializer and constructor defaults. Explicit `null` must be compatible with the declared type. Use the Form path when you need to distinguish omitted PATCH fields from explicit nulls on an existing model.

#### OpenAPI discovery for DTO actions

The example uses the optional OpenApiDocBundle. Keep each class in its own
autoloadable file. The scanner reads `__invoke()` on a class with both
`#[Operation]` and `#[Route]`. A route on a controller method alone is skipped.
Omit the explicit request schema to infer the DTO. The success schema describes
the object inside `data`. The generator also documents strict JSON objects,
query defaults, keyed `deepObject` filters, 422 problem details and transport
errors. Run `php bin/console openapi-doc:generate` after changing DTOs.

### Controller Traits

Use `FormTrait` for standard HTML form submissions and `ApiFormTrait` for JSON API endpoints.

`handleFormCall()` accepts a form class or instance, handles the request, and returns a view or response. `handleApiCall()` does the same for API endpoints -- it automatically parses JSON payloads for `MutationForm` types and merges uploaded files. For `multipart/form-data` and urlencoded requests the text and nested fields come from the request body (including `_token`) and uploaded files replace body values with the same key; for JSON requests only the JSON body (plus files) is used and stray form fields are ignored. Multipart and urlencoded bodies of PUT and PATCH requests are parsed too: `Request::createFromGlobals()` uses PHP's `request_parse_body()` (PHP 8.4+, so on the required PHP 8.5 there is no difference to POST; `PhpParsesPutPatchMultipartTest` proves it against the built-in server).

`onFormSubmitted()` checks validity, returns a `ValidationFailedView` on failure, or invokes the callback on success:

```php
use ChamberOrchestra\FormBundle\ApiFormTrait;
use ChamberOrchestra\ViewBundle\View\ViewInterface;
use Symfony\Component\HttpFoundation\Request;

final class SearchCourseAction
{
    use ApiFormTrait;

    public function __invoke(Request $request): ViewInterface
    {
        $form = $this->createForm(SearchCourseForm::class);
        $form->submit($request->query->all());

        return $this->onFormSubmitted($form, function (SearchCourseData $dto) use ($request) {
            $entities = $this->er->searchCourses(
                $pagination = $this->getPagination(['per_page_limit' => $this->getPerPageLimit($request)]),
                $dto->query,
                $dto->brands,
                $dto->topics,
                $dto->products,
                $dto->durations
            );

            return new PaginatedView($entities, $pagination, CourseView::class);
        });
    }
}
```

### API Form Types

Extend `QueryForm` for GET requests or `MutationForm` for POST/PUT/PATCH requests. Both disable CSRF protection by default and use empty block prefixes for clean JSON input/output.

`handleApiCall()` checks the request method against the form's configured `method` option before submitting a `MutationForm`; a mismatch throws `SubmittedFormRequiredException` (HTTP 400) and the callback is not invoked. `MutationForm` defaults to `POST`, so PUT/PATCH endpoints must set it explicitly: `'method' => 'PATCH'`.

CSRF is off by default because bearer-token APIs are not exposed to it. For cookie-authenticated endpoints enable it per form (`'csrf_protection' => true`) and send the token as `_token` in the JSON body (or a form field for multipart requests); it is validated on submit. Real CSRF validation needs `symfony/security-csrf` (a dev dependency of this package, install it in your app).

### Data Transformers

| Transformer | Description |
|---|---|
| `TextToBoolTransformer` | Converts `"true"`, `"1"`, `"yes"` to boolean |
| `DateTimeToNumberTransformer` | Converts Unix timestamps to `DateTimeInterface` objects |
| `ArrayToStringTransformer` | Converts arrays to/from comma-separated strings |
| `JsonStringToArrayTransformer` | Parses JSON strings to arrays (empty string and `null` give `null`; JSON scalars and non-string input throw `TransformationFailedException`) |

### HiddenEntityType

Loads Doctrine entities by ID from a hidden form field. Supports a custom `query_builder` option with secure parameterized queries.

### UniqueField Validator

Validates field uniqueness against Doctrine repositories. Supports multiple fields, closure-based exclusions, custom normalizers, and targeted error paths.

### ProblemNormalizer

Extends Symfony's `ProblemNormalizer` to translate exception messages when the exception implements `TranslatableExceptionInterface`. This ensures localized error messages in RFC 9457 problem detail responses.

### Security and behaviour notes

- `HiddenEntityType` without `query_builder` loads any entity of `class` by id: this is a lookup, not an authorization check. Pass a scoped `query_builder` (tenant / owner / status conditions) or validate access with a voter in the consumer. The given builder is cloned per submit and never modified.
- `UniqueField` is a UX validator and races under concurrency: always add a database unique constraint.
- Upgrade notes: `MutationForm` endpoints now reject requests whose method differs from the form's `method` option; `CollectionUtils::sync()` now adds duplicate target elements once.

## Response Views

| View | HTTP Status | Description |
|---|---|---|
| `SuccessView` | 200 | Empty success response |
| `ValidationFailedView` | 422 | Form validation errors with structured `ViolationView` items |
| `FailureView` | Configurable | Generic error response |
| `RedirectView` | 301/302 | Redirect response for AJAX requests |
| `SuccessHtmlView` | 200 | HTML fragment response for AJAX requests |

## Testing

Install dependencies and run the full test suite:

```bash
composer install
./vendor/bin/phpunit
```

The integration test kernel (`tests/Integrational/TestKernel.php`) boots a minimal Symfony application with in-memory SQLite for Doctrine tests.

## License

MIT

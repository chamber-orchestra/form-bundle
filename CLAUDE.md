# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

ChamberOrchestra Form Bundle is a Symfony bundle that streamlines JSON-first form handling for APIs. It provides controller helpers, specialized form types, data transformers, and RFC 7807-style error views for consistent API responses.

## Build and Test Commands

```bash
# Install dependencies
composer install

# Run all tests
./vendor/bin/phpunit

# Run specific test file
./vendor/bin/phpunit tests/Unit/FormTraitTest.php

# Run tests in specific directory
./vendor/bin/phpunit tests/Unit/Transformer/
```

## Architecture

### Core Traits

**FormTrait** (`src/FormTrait.php`): Base trait for form handling in controllers. Provides methods for creating responses (`createSuccessResponse()`, `createValidationFailedResponse()`, `createRedirectResponse()`), handling form submission flow (`handleFormCall()`, `onFormSubmitted()`), and serializing form errors into structured violations.

**ApiFormTrait** (`src/ApiFormTrait.php`): Extends `FormTrait` for API controllers. Key method is `handleApiCall()` which automatically handles JSON payloads for `MutationForm` types and merges file uploads. Uses `convertRequestToArray()` to parse JSON content and merge with uploaded files.

### API input modes

- Keep `handleApiCall()` for existing endpoints. Use `ApiFormTrait::handleApiForm($type, $callback, data: $model, options: ['method' => 'PATCH'])` to build and submit a fresh form with server-owned initial data and options. Keep Form for dynamic fields, subscribers, transformations, uploads, scoped entity lookups, CSRF and PATCH preserving omitted fields. Never cache live forms. Move only visual work into `buildView()` or `finishView()`. API submission skips both and still needs view transformers.
- For automatic OpenAPI discovery use class-level `#[Operation]` and `#[Route]` with the DTO arguments on `__invoke()`. Omit explicit request overrides to infer the input. Match the success envelope to the actual return value. Verify with the OpenApiDocBundle compatibility suite using `FORM_BUNDLE_DIR` set to this checkout.
- Use `ChamberOrchestra\FormBundle\Attribute\ApiPayload` for one JSON object and `ApiQuery` for filters (optional `key`). Require Symfony Serializer and Validator. Map dedicated DTOs with typed properties and constraints. Preserve the `MapRequestPayload` and `MapQueryString` ancestry for OpenAPI. Pass serializer and validation groups separately. DTOs have no Form events, implicit form trimming, entity authorization or automatic CSRF. Enforce access and CSRF for cookie-authenticated writes. DTO constructor defaults do not implement PATCH updates.
- `ApiInputListener` runs between controller access checks and Symfony's native payload listener. Scope mapping to the opted-in parameter, keep extra-field rejection and type checks, and avoid changing the shared Request or native mappings. Return the bundle's 422 `ValidationFailedView` with dotted paths, underscore IDs and no raw input parameters. Preserve 400/413/415 for body transport errors.
- Run `vendor/bin/phpunit --filter 'ApiInputTest|ApiFormEventsTest'` when changing either path. The kernel cases cover mapping and serialized problem details. The form cases compare the event trace, transformed values and errors against native submission, including `POST_VALIDATE`.

### Form Type Hierarchy

**API Base Types** (`src/Type/Api/`):
- `GetForm`: For GET requests, sets method to GET
- `PostForm`: For POST requests, sets method to POST
- `QueryForm`: Extends `GetForm`, disables CSRF
- `MutationForm`: Extends `PostForm`, disables CSRF for JSON mutations

All API form types use empty `block_prefix` to avoid HTML name prefixes in JSON responses.

**Custom Types** (`src/Type/`):
- `BooleanType`: Text input that transforms to boolean via `TextToBoolTransformer`
- `TimestampType`: Integer input that transforms to DateTime via `DateTimeToNumberTransformer`
- `HiddenEntityType`: Hidden field that loads entities by ID from Doctrine repositories

### Data Transformers

Located in `src/Transformer/`:
- `TextToBoolTransformer`: Converts string values ("true", "1", "yes") to boolean
- `DateTimeToNumberTransformer`: Converts Unix timestamps to DateTime objects
- `ArrayToStringTransformer`: Converts arrays to comma-separated strings
- `JsonStringToArrayTransformer`: Parses JSON strings to arrays

### View Types

All views extend `ChamberOrchestra\ViewBundle\View\ViewInterface` (from chamber-orchestra/view-bundle):
- `FailureView`: Generic error response with HTTP status
- `ValidationFailedView`: Form validation errors (422 status) with structured violations
- `ViolationView`: Individual field violation with id, message, parameters, and path
- `RedirectView`: Redirect response for AJAX requests
- `SuccessHtmlView`: HTML fragment response for AJAX requests

### Validation

**UniqueField** constraint (`src/Validator/Constraints/`): Validates field uniqueness against Doctrine repositories. Use `repositoryMethod` to specify custom query method, `fields` to check multiple columns, and `errorPath` to target specific form field.

### Service Configuration

Services are autowired and autoconfigured via `src/Resources/config/services.php`. The config excludes `DependencyInjection`, `Resources`, `Exception`, `Transformer`, and `View` directories from auto-loading.

## Testing

Check `CollectionUtils::sync()` with sparse keys, duplicate values and custom iterators. Only the exact Doctrine `ArrayCollection` class can skip iteration. Field validation must consume the entire input, including a trailing newline.

- **Unit tests**: `tests/Unit/` - Test individual classes in isolation
- **Integration tests**: `tests/Integrational/` - Test bundle integration with Symfony and Doctrine
- **Test kernel**: `tests/Integrational/TestKernel.php` boots minimal Symfony application with FrameworkBundle, ChamberOrchestraViewBundle, ChamberOrchestraFormBundle, and optionally DoctrineBundle with in-memory SQLite

When writing tests, follow the existing pattern: Unit tests under `tests/Unit/` mirroring the `src/` structure, integration tests under `tests/Integrational/` for service wiring and Doctrine integration.

## Code Style

- PHP 8.5+ with strict types (`declare(strict_types=1);`)
- PSR-4 autoloading: `ChamberOrchestra\FormBundle\` → `src/`
- One class/interface/trait per file matching the filename
- Follow existing code formatting (PSR-12 conventions)

## Dependencies

- Requires Symfony 8.2 components, PHP 8.5, Doctrine ORM 3.6, and chamber-orchestra/view-bundle 8.0
- Main branch is `8.0` for Symfony 8 compatibility

## Regression checks for 8.2.4

Run `CollectionUtilsTest` and `HiddenEntityTypeQueryBuilderIntegrationTest`. Cover duplicate values, sparse keys and custom removal hooks. Preserve caller-owned DQL placeholders.

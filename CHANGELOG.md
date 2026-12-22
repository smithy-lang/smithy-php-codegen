# Changelog

## 0.1.0-RC.12 - 2026-12-22

### Breaking changes

- withMaxItems() moves from Paginator to the new ItemPaginator, which generated clients return for operations that model both items and a page size. Paginator is now extensible.

### Features

- Declare modeled errors and the service exception with @throws on generated operation methods.
- Add ItemPaginator and AbstractClient::createItemPaginator() so withMaxItems() is available only where the operation supports it.

### Enhancements

- Generated code no longer carries docblock tags that only repeat the native type, e.g. `@return void`.

### Miscellaneous

- Add native return and param types to closures and arrow functions.

## 0.1.0-RC.11 - 2026-12-21

### Bug fixes

- Keep an error's own class name when the name with the Exception suffix is taken.
- Build list and map variants in union create(). Alias the Schemas and SensitiveStringableTrait imports of a generated union file as ServiceSchemas and SmithySensitiveStringableTrait when a class in the file has that name.

## 0.1.0-RC.9 - 2026-12-12

### Breaking changes

- Generated clients use the shared Smithy\Core\Unit class for smithy.api#Unit. The generator no longer emits a Unit shape class, and ServiceProjection::$usesUnit is removed.
- Modeled error members whose PHP names match a non-private property of the parent exception are stored as modeled<Name> and read through getMemberValue().

### Features

- Prepend the @endpoint trait host prefix to the request host before signing. Set the DisableHostPrefixInjection client context value to turn it off.

### Bug fixes

- Alias the Schema import when a model class is named Schema.

### Miscellaneous

- Add tests that generated and runtime endpoint bytecode resolve identically.

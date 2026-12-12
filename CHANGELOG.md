# Changelog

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

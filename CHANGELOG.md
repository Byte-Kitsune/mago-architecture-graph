# Changelog

## 1.5.0 — 2027-01-01

- **Requires Mago 1.70 or later** (`^1.70`, previously `^1.50`). Tested with 1.70.0 and 1.74.1.
- **`scope_graph` is more than twice as fast** (11.8 s → 5.1 s on a synthetic 3,600-file project, where Mago alone takes 1.3 s). Reports are unchanged:
  - Files are parsed in parallel batches, and the engine sends about half as much data per syntax tree.
  - Duplicate declarations are found by the engine from the analyzed files. The extension no longer registers a codebase scan hook, which made Mago send every file to every worker.
  - Each syntax tree is searched once instead of once per node type.
- `scope_graph`: `f(?, $a)` creates a callable and is no longer a call edge; `$x |> f(?, $a)` calls `f` at once. Both backends agree.
- Add a `mago language-server` regression test, and document which rules Mago Guard now covers natively.
- Shared engine 0.5.0 (assets from Architecture Graph v1.5.0), built on the Mago 1.74.1 parser. It uses its own cache directory; update all companion packages together (Architecture Graph 1.5.0, Doctrine Query Budget 1.3.0, Symfony Wiring 1.4.0).
- The native parser accepts PHP 8.6 partial application placeholders (`f(?, $a)`, `f(name: ?)`). Such a file was reported as incomplete before. The same holds for `clone(object: $a)`, non-ASCII heredoc labels and other syntax that Mago fixed up to 1.74.1.
- **No macOS binaries any more.** On a Mac, build the engine once with `bin/install-native.php --build` (needs Rust); all three extensions use the result. This also works on Linux. The error for a missing binary names the command.
- Checks, builds and releases run locally with `tools/check.sh`, `tools/build-engine.sh` and `tools/release.sh`; the GitHub Actions workflows are removed. `tools/docker.sh` runs them in a container, so only Docker has to be installed.
- GNU Linux binaries need glibc 2.28 or later, whatever machine builds them.

## 1.4.5 — 2026-12-15

- Shared engine 0.4.2 (assets from Architecture Graph v1.4.5). It installs into its own cache directory, so cached 0.4.1 binaries are replaced; update all companion packages together (Architecture Graph 1.4.5, Doctrine Query Budget 1.2.2, Symfony Wiring 1.3.2).
- Native engine: build syntax trees by moving subtrees instead of re-serializing every nested node (about a third less engine work; emitted syntax trees are byte-identical), and add the shared engine's batched, parallel source indexing and query-budget optimizations used by Doctrine Query Budget.
- Native engine: buffer responses instead of writing them through the 1 KiB line buffer, and stop deep-copying results into the response envelope (syntax trees reach PHP about three times faster).
- Building PHP syntax nodes from the engine is about three times faster: each node class is prepared once and cloned instead of reflected per node.
- `scope_graph`: fetch the inferred receiver types of a file in one host request instead of one per method, skip the type query for `$this` receivers (their type is not used), and fetch declaring-method metadata for all newly indexed graph nodes at once. On a synthetic 5,300-file project the run time dropped from 64 s to 35 s; reports are unchanged.

## 1.4.4 — 2026-12-09

- Add `scope_graph.incomplete_level` (`error` by default, `warning` or `note`) to set the severity of `scope-graph-incomplete` issues. Gaps are still reported and proofs and the attestation keep `complete: false`.

## 1.4.3 — 2026-12-09

- Fall back to the type Mago inferred for the receiver expression when no constructor proof applies. Calls on local variables, parameters, method-return chains and reassigned or branched locals now become edges when the type is a union of named class-likes; `$this`/`static`, `mixed` and shapes stay unresolved.
- Resolve inherited methods to their declaring class (`LoggerData::withException()` declared in `BasicLoggable`) instead of reporting an absent call target; methods inherited from classes outside the namespace root are skipped like other external calls.
- Expand overridable dispatch over the complete class hierarchy: `$this->method()` and `static::method()` in non-final classes and inferred receiver types (including interfaces) produce an edge to every declaration a descendant can select. An incomplete or oversized hierarchy is reported explicitly.
- Resolve `parent::method()` calls.
- Unqualified calls to builtins in namespaced code (`array_map(fn ...)`, `usort(...)`, `call_user_func(...)`) are treated like their fully qualified form when no namespaced function of that name exists in the complete function set, so their eager callbacks are followed. Deferred closures stay incomplete.
- Nullsafe method calls (`$a?->b()`) are followed like ordinary calls.
- Index enum methods (enums dispatch like final classes); engine-provided `cases()`, `from()` and `tryFrom()` have no source body and are no longer reported as unindexed targets.
- Accept inferred `static`/`$this` return types, intersections, enum (case) types and templates bounded by a class as receivers; all are expanded over the class hierarchy.
- Constructors inherited from classes outside the namespace root (for example `\RuntimeException`) no longer make the graph incomplete.

## 1.4.2 — 2026-12-08

- Resolve calls through constructor-injected readonly properties in more cases: `readonly class`, readonly properties passed as arguments (for example to `new Consumer($this->dep)`), nullable types and public/protected readonly properties of final classes. Previously these produced "Unresolved instance receiver" and made `scope_graph` incomplete for most methods of typical Symfony services.

## 1.4.1 — 2026-12-08

- Shared engine 0.4.1 with the native syntax fixes below. It installs into its own cache directory, so cached 0.4.0 binaries are replaced; update all companion packages together (Doctrine Query Budget 1.2.1, Symfony Wiring 1.3.1).
- Native syntax frontend: emit enums and enum cases, `match`, `for`, `switch`, `break`/`continue`, `echo`/`print`, `isset`/`empty`/`exit`/`die`/`eval`/`include`/`require`, `unset`, `global`, `static`, `clone`, casts, `@`, `~`, all binary and compound-assignment operators, interpolated strings/heredocs, magic constants, anonymous classes, list destructuring, variable variables, `goto` and asymmetric visibility. Engine 0.4.0 rejected these files, so most real-world files produced only "PHP parse failed".
- Multi-catch (`catch (A | B $e)`) now yields a flat name list instead of a `UnionType`, which crashed php-parser's `NameResolver` on every such file.
- Fix php-parser parity: `++$x`/`--$x` operand field, global fallback of unqualified constants (`PHP_EOL`), `self::$property` names, attributes and types on class and top-level constants.
- Query budget: evaluate every `match` arm (previously arms would have been skipped), count `echo` expressions, and invalidate list-destructured variables.
- A source that is not valid UTF-8 is rejected for that file only; it no longer breaks the shared engine session for every following file.
- "PHP parse failed" graph findings now include the underlying reason.
- Add `tests/native-ast-parity.php`, which compares the native AST with php-parser for any set of files.

## 1.4.0 — 2026-11-09

- Publish the 1.4.0-RC1 functionality as a stable release: proven literal eager callback edges, declaration-only framework hook inventory and shared engine 0.4.0.
- Publish engine 0.4.0 Linux GNU/musl x86_64/arm64 and macOS arm64/x86_64 binaries with SHA-256 checksums as the shared asset source; update all engine-0.4.0 adapters together in a shared worker.

## 1.4.0-RC1 — pending project validation

- Follow proven literal eager callback edges; preserve deferred/generator/empty controls and unresolved graph gaps. Expose declaration-only framework hook inventory.
- Synchronize shared engine 0.4.0 and its separate cache with the Doctrine Query Budget callback-effects candidate.
- Preserve extension-specific policy behavior and add shared callback/evaluation-order regression tests.
- Until candidate release assets exist, use a matching local/CI engine through `MAGO_NATIVE_ENGINE`; update all three adapters together in a shared worker.

## 1.3.2 — 2026-10-13

- Add statically linked Linux musl binaries and SHA-256 checksums for x86_64 and aarch64/arm64.
- Automatically detect the loaded libc; use separate musl cache paths and a static musl fallback when libc is unknown.
- Validate ELF architecture and absence of dynamic loader/shared-library dependencies; execute fixture parity tests natively and PHP runtime checks in Alpine for both architectures.
- Preserve engine 0.3.0 and use Architecture Graph 1.3.2 as the shared asset source.

## 1.3.1 — 2026-10-13

- Add Linux aarch64/arm64 release binaries and SHA-256 checksums, with automatic shared-cache installation.
- Build and run the complete extension fixture suite on native Linux ARM runners with minimum and latest supported Mago; validate uploaded executable architecture.
- Preserve engine 0.3.0 and existing analysis behavior; use the stable Architecture Graph 1.3.1 assets for shared downloads.

## 1.3.0 — 2026-10-13

- Publish the tested RC3 functionality as a stable release with Rust engine 0.3.0 as the default computational backend.
- Download verified Linux x86_64 and macOS arm64/x86_64 engine assets from the stable Architecture Graph 1.3.0 release.
- Preserve corrected callable binding, real recursion checks, conservative higher-order query bounds and opt-in native tracing.

## 1.3.0-RC3 — pending validation

- Fix false query-budget recursion and query counts caused by executing first-class callable targets during binding. Preserve binding-expression effects, actual recursive-call detection and incomplete higher-order bounds.
- Use engine 0.3.0 and its separate cache so the corrected evaluator is selected; synchronize the shared kernel across all three extensions.

- Add an operator-selected native trace file so recursion paths survive Mago worker stderr capture; preserve the shared engine adapter across all three extensions.

## 1.3.0-RC2 — pending validation

- Make Rust the default computational backend; require a compatible engine and remove automatic PHP grammar fallback.
- Install verified platform assets into one shared cache and provide offline/preinstall controls.
- Test Linux and both macOS architectures, default selection and complete reference-report parity.
- Add opt-in recursion traces and neutral delegation regressions; project-specific parity investigation remains pending.

## 1.3.0-RC1 — 2026-10-12

- Add an opt-in shared Rust computational backend selected by `MAGO_NATIVE_ENGINE`, retaining the version-matched PHP SDK adapter.
- Verify native strict mode and complete fixture-report parity in CI against the minimum and latest supported Mago versions.
- See `NATIVE_BACKEND.md` for migrated components, bounded transport, compatibility fallback and platform status.

## 1.2.0 — 2026-10-12

- Check literal class references by default, including constructor types and other references in the same namespace without imports. Policies can explicitly select `dependency_mode: imports` to preserve the historical behavior.
- Add real-Mago regression coverage for ten unimported peer-entrypoint dependencies, declaration-path resolution, duplicate references and allowed self/data dependencies.

## 1.1.0 — 2026-10-12

- Allow Mago >=1.50.0,<2.0.0 instead of restricting dependencies to the 1.50 minor series.
- Use a major-version pin in executable Mago configurations and test the supported API floor plus latest compatible 1.x in CI.

- Add explicit public-entrypoint grants from configured source modules without relaxing internal visibility, layer checks, peer restrictions, or owner isolation.
- Add target-side internal entrypoint restrictions independent of folder names, and narrowly configured shared-data entrance exceptions.
- Add optional resolved literal class dependencies beyond imports, with alias/group/type support and explicit coverage errors on parse or size limits.
- Add wildcard graph scope paths and named captures, with namespace-segment target patterns bound to the original entry throughout transitive traversal.
- Resolve graph permission specificity deterministically and retain capture bindings in graph evidence.
- Verify positive and negative instance rules, unsafe configurations, and repeated real Mago reports using fictional workshop fixtures.

## 1.0.0 — 2026-10-12

- Publish the existing analyzer and inspection APIs as the first stable release.
- Set extension and analysis-attestation version metadata to `1.0.0`.
- Update installation instructions to use the stable package version.
- Preserve conservative analysis, explicit incomplete evidence, and existing bounds.

## 0.1.0-beta.17

- Add reusable configured declaration comment metadata and exact direct-use annotation sites to full-source graph exports.
- Default markers: `[DEV COMMENT]`, `@deprecated`, `@todo`, and `@see`; configure marker severity or disable extraction.
- Distinguish interface type notes on implementing class names from interface method notes on implementation signatures and resolved direct calls.
- Preserve the existing graph schema and policy behavior; bound extraction, reject ambiguous declarations, and expose UTF-8 byte column encoding.

## 0.1.0-beta.16

- Add `ArchitectureGraphExtension::inspect()` for complete Mago source call graphs without boundary-policy enforcement.
- Export one-based source locations, service-instance identities, configured entry scopes, actual call edges and explicit incomplete coverage through a sidecar observer.
- Add an optional graph observer to `create()`; graph exports are independent of method permission findings.
- Bound exports to 50,000 nodes and 250,000 edges, and verify arbitrary source directories/namespaces and injection-only exclusion using a real Mago worker.
- Preserve existing policy validation and enforcement semantics.

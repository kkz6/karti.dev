# Development conventions

Follow Monica’s Laravel conventions for new work. Keep changes small and apply these conventions to the code you touch.

- Keep each feature inside its module. Use strict types, explicit parameter and return types, and named arguments when several values could be confused.
- Keep controllers responsible for authorization, request validation through Form Requests and HTTP responses. Put each write operation in a focused action with a typed `handle()` method. Keep transaction boundaries, row locks, retry protection and after-commit dispatch together.
- Use small, screen-specific ViewModels for read operations. Share the same data and permission checks across Inertia pages, drawers and JSON endpoints. Fetch related rows in batches and reuse calculated values within one render. Keep business calculations in domain services.
- Use backed enums for finite states and exhaustive matches for transitions. Keep distinct concepts such as invoice lifecycle, settlement and delivery separate. Preserve stored values and public payloads. Type the corresponding React props.
- Use the existing shared React controls. Give users clear labels, keyboard focus and field-specific validation messages.
- Test observable behaviour in Pest, including denied access and failure paths. For list queries, compare a small page with a fuller page and assert output as well as query growth. Run the affected tests, Pint in check mode and the relevant type checks before submitting.

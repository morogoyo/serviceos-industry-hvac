# Changelog

## Unreleased

### Security

- `GET /crm/v1/hvac/submissions` and `GET /crm/v1/hvac/submissions/{id}` require a logged-in user with the `manage_options` capability. ServiceOS CRM does not register a custom capability; its admin menus, including industry module pages, use `manage_options`. Anonymous requests receive 401. Signed-in users without that capability receive 403. The Field Checklists admin screen still works, because it calls these routes with `rest_do_request()` as the logged-in administrator.
- Submission responses use an explicit column list. `raw_json` is never selected or returned. `page` and `per_page` must be positive integers, and `per_page` is capped at 100.
- Rows are limited to the site business in `service_os_crm_business_id`. `hvac_submissions` has no `business_id`, so the filter joins `client_id` to `crm_clients.business_id`. Submissions with no client are treated as belonging to that configured business. A client from another business is omitted, and the detail route returns 404. If the business option is unset or `crm_clients` is missing, the list is empty and detail is 404 rather than an unscoped dump.

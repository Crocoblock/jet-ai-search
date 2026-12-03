---
id: ADMIN-001
type: admin
relationships: ["CORE-001", "INDEX-001", "SEARCH-001", "STORE-001", "API-002"]
implements_with: {"files": ["includes/admin-page.php", "includes/settings.php", "assets/src/admin.js", "assets/js/admin.js"]}
acceptance_criteria: ["The adapter matrix reflects server registry and probe results.", "Enable persists the target as the site default only after activation succeeds.", "Both Update Settings buttons save the search settings.", "Confirming a successful clear reloads the page."]
---

# ADMIN-001. Settings and index administration

## Status

- Last updated: 2026-12-01
- Related: [CORE-001 · Plugin bootstrap and request dispatch](CORE-001.md), [INDEX-001 · Bulk indexing, statistics and post lifecycle](INDEX-001.md), [SEARCH-001 · Shared semantic search contract](SEARCH-001.md), [STORE-001 · Vector index contract and backend registry](STORE-001.md), [API-002 · Configurable embedding dimension](API-002.md)

## Summary

Settings → AI Search lets an administrator configure search and start or clear the index.

## Goals

Persist configuration and display indexing progress.

## Non-goals

The settings screen has no frontend search widget.

## User-facing behavior

Select All, By request or None, set strictness (Euclidean distance from 0 to 2 in hundredths) and a results limit (1–100), and toggle auto-fetch per type. Fetch starts at chunk 1, shows done / total, follows has_next sequentially and clears progress on completion.

The settings page renders one row per registered adapter, including registered adapters whose probe fails. The table uses the registry order and has five columns.

| Column | Contents |
| --- | --- |
| Name | Display the adapter name with its short description underneath. |
| Is supported | Show Yes or No from the environment probe. For No, show the reason. |
| Is enabled | Show Yes for the current site default and No for every other row. When the current default is unsupported, show a red warning icon beside Yes in this cell. Give the icon the accessible label “Enabled adapter is unsupported”. |
| Instructions how to setup | Show the adapter’s setup steps, including for unsupported adapters. |
| Enable | Enable the button for a supported, inactive adapter. Disable it for the active adapter, unsupported adapters, and while an activation is pending. |

Enable is independent of Update Settings. Show the target and rebuild status during a switch. Keep the current row marked enabled until the server confirms activation, then update the matrix. On failure show the error and refresh the server state. Reloading the page during a rebuild restores the pending state.

Load the adapter matrix independently of index statistics. If the active adapter cannot supply counts, show “Unavailable” for affected fetched counts and a safe reason. Preserve available WordPress totals and the Enable action for supported alternatives. A count failure alone does not change the support probe result.

If a switch requires recovery from WordPress, show the post-type selector and confirmation described in [STORE-001](STORE-001.md#switching-adapters). Dismissing it preserves the current selection. On reload, resume a pending switch in bounded requests. A terminal failure clears the busy state, displays the server diagnostic and allows retry.

## Admin UI contract

render_page enqueues wp-components CSS and the bundled JS with wp-api-fetch, wp-components, wp-element and lodash. The React app mounts at #jet_ai_search_app. Controls edit local state. Saves POST JSON to admin AJAX with a query-string nonce. The fetch selector starts at post. Clear requires browser confirmation.

## Data model

The jet-ai-search option defaults to api_key="" (stored encrypted, see [API-001](API-001.md)), mode="all", strictness=0.7, limit=10 and auto_fetch=[]. The active backend ID defaults to `mysql_scan` for sites without a saved ID. Save and validate backend changes through the registry in [STORE-001](STORE-001.md). Ordinary settings saves preserve the active ID when no backend change is requested. Local saving and fetching flags are transient. Switch checkpoints and failure diagnostics are site-scoped server state.

## Server-side contract

settings.dispatch_update checks nonce, capability and nonempty settings. Ordinary settings accept recognized keys, use defaults for omitted values (except `embedding_dimension`, which keeps its resolved value and is validated as in [API-002](API-002.md)), and are saved with autoload disabled. The dedicated Enable request sends the target ID with the admin AJAX nonce. The handler requires `manage_options`, validates the nonce, and applies the live registry and activation rules in STORE-001. The UI refreshes the authoritative snapshot after activation and while checking pending status. Ordinary settings saves cannot activate an adapter. Reads overlay saved values on defaults.

## Extensibility

Filter `jet-ai-search/settings-sections` on requests that read or save extension settings. Key sections by a unique integration ID. Each section provides a `title` and keyed `fields`. Each field provides a string `label`, a string `default`, and a `choices` map of value to label. Every default must be a registered choice. Use lowercase keys accepted by `sanitize_key()` for section and field IDs. The admin app displays these sections in registration order after the core sections. Every Update Settings button submits the same form.

The server saves approved choices under `extensions[section][field]` in the settings option. Registered choices are validated as strings against the field’s map. An invalid registered choice rejects the settings save. Unknown submitted fields are ignored, and a save preserves omitted values, including values of inactive integrations. `Settings::get_extension_setting( $section, $field )` returns the resolved choice or `false` if the field is unregistered. The settings screen receives registered fields and their resolved values in `JetAISearchData.settings_sections`.

When WooCommerce is active, the module registers a WooCommerce section with the Out-of-stock handling field. Its choices are Default (`default`), Hide (`hide`), and Show at end (`show_at_end`). Default applies on an existing or fresh installation without a saved choice. [Search behavior](SEARCH-001.md#woocommerce-stock-policy)

On the plugin settings page, PHP exports the adapter snapshot to the existing global `window.JetAISearchData.vector_index` alongside settings, nonce, stats and post_types. The snapshot contains:

- `adapters` — an ordered array of records containing `id`, `name`, `description`, `setup_instructions` (ordered text steps), `supported` (boolean), and `reason` (text, empty when supported).
- `active_id` — the effective site default, including the legacy default resolved by the registry.
- `pending` — null or a record containing the target `id` and a user-facing rebuild `status`.
- `last_switch_error` — null or the failed target ID and a safe message. Clear it when a new switch starts. An Enable response requiring recovery identifies the target and requests scope confirmation before starting that job.

In the sibling `stats` payload, use null for unavailable fetched counts and a safe diagnostic. Zero represents a successful count.

React renders text as text and derives each row’s enabled state from `active_id`. Adding a registered implementation supplies its row without a JavaScript change. The snapshot contains display data only. Factories, probe code, credentials and raw database errors stay out of the adapter payload.

## Performance considerations

The compiled script version includes time(), defeating reuse across page loads.

## Security considerations

The API key is stored encrypted in the option ([API-001](API-001.md)) and localized decrypted, in full, to the admin page. UI ranges and types are not enforced on the server.

## Observability / debugging

Save failures alert the response or exception. A rejected fetch promise clears the busy state silently.

## Acceptance criteria

- [ ] Both Update Settings buttons save the search settings.
- [ ] Each registered adapter contributes one row with all five columns and its own instructions.
- [ ] The red warning icon appears in the Is enabled cell exactly when the row is enabled and unsupported. The Is supported cell shows No and the probe reason.
- [ ] With an unsupported active adapter and failed statistics, the matrix renders its warning, affected counts show Unavailable, and a supported alternative can be enabled through confirmed recovery when needed.
- [ ] Closing the page mid-batch and reopening it resumes progress. A terminal error survives reload and leaves Enable available for retry.
- [ ] A stale supported flag, unknown ID, invalid nonce, or insufficient capability cannot authorize activation.
- [ ] Enable persists a successful switch across reloads. A failed switch preserves the active ID and displays the failure.
- [ ] Confirming a successful clear reloads the page.

## Test plan

Change a toggle and limit together, save with either button and reload. Cancel then confirm Clear Fetched Content on a fixture site. Render a fixture registry with active, supported inactive, and unsupported adapters. Change probe support after page load and attempt Enable. Check pending, failed, and successful switches across reloads.

## Open questions / Known issues

Fetch is enabled by an unsaved key and sends it, but the writer uses the saved key. Statistics remain the original snapshot after Fetch completes. A malformed auto_fetch value can break the array-typed Auto_Fetch constructor.

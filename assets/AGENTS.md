# Settings screen assets

- Edit `src/admin.js`. Webpack and Babel compile its JSX into the tracked `js/admin.js` bundle that WordPress serves. Include the rebuilt bundle with changes to the source.
- From this directory, run `npm install` to install dependencies. Use `npm run dev` for development or `npm run build` for production. Both scripts watch for changes. For a one-time production build after installation, run `npx webpack --mode production`.
- The app uses WordPress-provided `wp.element`, `wp.components`, and `wp.apiFetch`. Its mount point (`jet_ai_search_app`), script dependencies, and initial `JetAISearchData` object come from `includes/admin-page.php`. Keep the PHP and JavaScript sides in sync when changing the settings, stats, nonce, or post type data.
- Requests go to `window.ajaxurl` with the `jet_ai_search_dispatch` action and the nonce in the query string. The JSON body selects `settings.dispatch_update`, `data.dispatch_fetch`, or `data.dispatch_clear`. Fetch starts at chunk 1 and advances while `response.data.has_next` is true. Progress uses `done` and `total`.
- Check UI changes in **Settings → AI Search**. For settings changes, save and reload to verify persistence. For fetch changes, use more than ten eligible posts to exercise progress across requests.

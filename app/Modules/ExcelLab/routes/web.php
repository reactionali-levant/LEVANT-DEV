<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Excel Lab module — Web routes
|--------------------------------------------------------------------------
|
| Mounted at /tools/excel-lab/* by the Platform's ModuleRegistry. Empty
| in Phase 0 — when no module web route matches, the platform's SPA
| catch-all serves the React shell, which renders the (hidden) Excel Lab
| placeholder page at /tools/excel-lab.
|
| The page is intentionally NOT linked from Sidebar.tsx; it is reachable
| only by direct URL while the platform is being built up.
|
*/

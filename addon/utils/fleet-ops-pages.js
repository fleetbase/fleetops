// The page tree lives in extension.js: the console copies that file verbatim into the
// host app, so it cannot import engine modules. The engine reads it from there.
export { FLEET_OPS_PAGE_SECTIONS, FLEET_OPS_PAGE_COUNTS, FLEET_OPS_PAGES_REGISTRY, CANVAS_PAGES_FLAG, buildFleetOpsPagePanels, registerFleetOpsPages } from '../extension';

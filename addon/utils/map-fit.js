/** The padding that puts something in the middle of what the windows leave of the map. */
export default function mapFit(mapManager) {
    const free = mapManager.visibleStretch(null, 160);
    const left = free ? free.left : 60;
    const right = free ? window.innerWidth - free.right : 60;
    return { paddingTopLeft: [Math.max(0, left) + 56, 110], paddingBottomRight: [Math.max(0, right) + 56, 150], maxZoom: 15, singlePointZoom: 14, panBy: [0, 0] };
}

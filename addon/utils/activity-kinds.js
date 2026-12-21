/** How a change reads on the story's rail: its icon and colour, from its activity code or title. */
const CHANGE_KINDS = [
    { match: /cancel|fail/, icon: 'ban', tone: 'critical' },
    { match: /complete|deliver|drop/, icon: 'check', tone: 'ok' },
    { match: /pick|scan|load/, icon: 'qrcode', tone: 'ok' },
    { match: /arriv/, icon: 'location-dot', tone: 'violet' },
    { match: /start|enroute|en_route|transit|driver/, icon: 'truck', tone: 'teal' },
    { match: /dispatch|assign/, icon: 'paper-plane', tone: 'indigo' },
    { match: /creat/, icon: 'plus', tone: 'neutral' },
];

export function changeKind(status) {
    const text = `${status?.code ?? ''} ${status?.status ?? ''}`.toLowerCase();
    return CHANGE_KINDS.find((kind) => kind.match.test(text)) ?? { icon: 'circle', tone: 'neutral' };
}

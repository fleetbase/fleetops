/** A name's initials: the first letters of its first two words ("Ava Driver" → "AD"). */
export default function initialsOf(name) {
    return String(name ?? '')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => word.charAt(0).toUpperCase())
        .join('');
}

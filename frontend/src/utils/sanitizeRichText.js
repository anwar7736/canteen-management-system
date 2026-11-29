import DOMPurify from 'dompurify';

const ALLOWED_TAGS = [
    'a', 'blockquote', 'br', 'em', 'h1', 'h2', 'li', 'ol', 'p', 's', 'span', 'strong', 'u', 'ul',
];
const ALLOWED_ATTR = ['class', 'data-list', 'href', 'rel', 'target'];

export default function sanitizeRichText(html) {
    return DOMPurify.sanitize(html, {ALLOWED_TAGS, ALLOWED_ATTR});
}

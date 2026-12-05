// Brand description: the product descriptions' editor, but only the structure is kept so that
// pasted fonts, colours and backgrounds don't follow the text onto the brand's page
var purifyConfig = {
    ALLOWED_TAGS: ['p', 'br', 'div', 'b', 'strong', 'i', 'em', 'u', 'a', 'ul', 'ol', 'li'],
    ALLOWED_ATTR: ['href', 'target'],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false
};

$('#description').summernote({
    height: 200,
    toolbar: [
        ['style', ['bold', 'italic']],
        ['view', ['codeview']]
    ]
});

// Sanitize and convert presentational tags to semantic
function sanitizeContent(content) {
    var clean = DOMPurify.sanitize(content, purifyConfig);
    clean = clean.replace(/<b>/g, '<strong>').replace(/<\/b>/g, '</strong>');
    clean = clean.replace(/<i>/g, '<em>').replace(/<\/i>/g, '</em>');
    return clean;
}

// Sanitize when leaving code view
$('.note-editor').on('click', '.note-btn-codeview', function() {
    var $editor = $(this).closest('.note-editor');
    var $textarea = $editor.prev('textarea');

    // If exiting codeview (was in codeview, now leaving)
    setTimeout(function() {
        if (!$editor.hasClass('codeview')) {
            var content = $textarea.summernote('code');
            var clean = sanitizeContent(content);
            if (content !== clean) {
                $textarea.summernote('code', clean);
            }
        }
    }, 100);
});

// Also sanitize on form submit
$('#brand-form').on('submit', function() {
    var $field = $('#description');
    $field.summernote('code', sanitizeContent($field.summernote('code')));
});

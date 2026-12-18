$(document).ready(function() {
    var contentTop = $('#page-content').offset().top;

    showHideTopLink(contentTop);

    $(window).scroll(function() {
        showHideTopLink(contentTop);
    });

    $('#page-top-link').click(function() {
        $('html, body').animate({ scrollTop: 0 }, 'fast');
        return false;
    });

    $('#file-info-modal').on('show.bs.modal', function(event) {
        var trigger = $(event.relatedTarget);
        $('#file-info-title').text(trigger.attr('data-name'));
        var size = trigger.attr('data-size');
        var readableSize = trigger.attr('data-size-readable');
        var sizeLabel = size ? size + ' 字节' : '-';
        if (size && readableSize) {
            sizeLabel = readableSize + '（' + sizeLabel + '）';
        }
        $('#file-info-size').text(sizeLabel);
        $('#file-info-time').text(trigger.attr('data-time'));
    });
});

function showHideTopLink(elTop) {
    if($('#page-navbar').offset().top + $('#page-navbar').height() >= elTop) {
        $('#page-top-nav').show();
    } else {
        $('#page-top-nav').hide();
    }
}

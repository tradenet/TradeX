// Adds the control panel's CSRF token to every same-origin jQuery AJAX
// request as an X-CSRF-Token header. cp/xhr.php refuses requests without it.
//
// jQuery 1.3 triggers ajaxSend after xhr.open() and before xhr.send(), so
// request headers can still be set here. Forms are not given a hidden token
// field: every control panel form posts through ajaxForm (XHR), and the
// network login form is re-pointed at other sites before it is submitted.
(function($)
{
    function csrfToken()
    {
        return $('meta[name="csrf-token"]').attr('content') || '';
    }

    function isSameOrigin(url)
    {
        if( !url )
        {
            return true;
        }

        var a = document.createElement('a');
        a.href = url;

        // Relative URLs resolve to the current page's origin
        return a.protocol === window.location.protocol && a.host === window.location.host;
    }

    $(document).ajaxSend(function(event, xhr, settings)
    {
        var token = csrfToken();

        if( token && isSameOrigin(settings.url) )
        {
            try
            {
                xhr.setRequestHeader('X-CSRF-Token', token);
            }
            catch(e) {}
        }
    });
})(jQuery);

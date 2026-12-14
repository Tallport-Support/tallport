{{-- Hidden on a page without one (no_footer: a team chat; footer_hidden: the inbox, beside its list): a page
     drawn in its place shows it again (js/app/router.js). --}}
@if (empty(app('request')->x_embed))
    <div class="footer" @if (!empty($__env->yieldContent('no_footer')) || !empty($footer_hidden)) hidden @endif>
        {!! App\Misc\BrowserApp::footer(Auth::user()) !!}
    </div>
@endif

{{-- Hidden on a page without one (no_footer: a team chat; footer_hidden: the inbox, beside its list): a page
     drawn in its place shows it again (js/app/router.js). --}}
@if (empty(app('request')->x_embed))
    <div class="footer" @if (!empty($__env->yieldContent('no_footer')) || !empty($footer_hidden)) hidden @endif>
        @if (!\Eventy::filter('footer.text', ''))
            &copy; 2018-{{ date('Y') }} {!! \Helper::productCreditHtml() !!} — {{ __('Free open source help desk & shared mailbox') }}
        @else
            {!! \Eventy::filter('footer.text', '') !!}
        @endif
        {{-- Show version to admin only --}}
        @if (Auth::user() && Auth::user()->isAdmin())
            <br/>
            @can('operate')<a href="{{ route('system') }}">{{ config('app.version') }}</a>@else{{ config('app.version') }}@endcan
        @endif
    </div>
@endif

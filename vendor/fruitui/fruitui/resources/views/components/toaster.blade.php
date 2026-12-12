@props(['duration' => 4000, 'message' => null, 'tone' => null])
@php([$message, $tone] = \FruitUI\Support\ComponentContract::toaster($duration, $message, $tone, $attributes))
<div role="status" aria-live="polite" {{ $attributes->except('role')->class(['f-toast']) }}
    x-data="{{ 'fruitToast('.json_encode(['duration' => (int) $duration, 'message' => $message, 'tone' => $tone, 'action' => isset($action)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT).')' }}"
    x-show="notice" x-cloak>
    <span x-text="notice"></span>
    @isset($action)
        <div class="f-toast__action" x-show="showAction">{{ $action }}</div>
    @endisset
    <div class="f-toast__action" x-show="actionLabel">
        <button type="button" class="f-button f-button--ghost f-button--small" x-text="actionLabel" x-on:click="runAction()"></button>
    </div>
</div>

<x-mail::message :preview="$preview ?? ($introLines[0] ?? null)" :reason="$reason ?? null" :action-url="$actionUrl ?? null">
@isset($trail)
<x-mail::trail :tone="$trail['tone']" :crumbs="$trail['crumbs']" />

@endisset
@if (filled($greeting ?: $subject))
# {{ $greeting ?: $subject }}

@endif
@foreach ($introLines as $line)
{{ $line }}

@endforeach
@if (!empty($facts))
<x-mail::facts :facts="$facts" />

@endif
@isset($actionText)
<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>

@endisset
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
</x-mail::message>

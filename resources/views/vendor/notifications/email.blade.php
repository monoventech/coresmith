<x-mail::message :preview="$preview ?? ($introLines[0] ?? null)" :trail="$trail ?? null" :headline="$greeting ?: $subject" :reason="$reason ?? null" :action-url="$actionUrl ?? null">
@foreach (array_slice($introLines, 0, 1) as $line)
{{ $line }}

@endforeach
@isset($steps)
<x-mail::steps :steps="$steps" />

@endisset
@isset($bar)
<x-mail::bar :bar="$bar" />

@endisset
@if (!empty($facts))
<x-mail::facts :facts="$facts" />

@endif
@isset($commit)
<x-mail::commit :commit="$commit" />

@endisset
@foreach (array_slice($introLines, 1) as $line)
{{ $line }}

@endforeach
@isset($actionText)
<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>

@endisset
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
</x-mail::message>

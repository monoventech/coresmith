@props(['preview' => null, 'trail' => null, 'headline' => null, 'reason' => null, 'actionUrl' => null])
<x-mail::layout>
@if (!empty($trail['crumbs']))
{{ implode(' / ', $trail['crumbs']) }}

@endif
@if (filled($headline))
# {{ $headline }}

@endif
{{ $slot }}

<x-slot:footer>
<x-mail::footer :reason="$reason" />
</x-slot:footer>
</x-mail::layout>

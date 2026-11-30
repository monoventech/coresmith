@props(['preview' => null, 'reason' => null, 'actionUrl' => null])
<x-mail::layout>
{{ $slot }}

<x-slot:footer>
<x-mail::footer :reason="$reason" />
</x-slot:footer>
</x-mail::layout>

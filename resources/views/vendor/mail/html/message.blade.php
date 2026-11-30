@props(['preview' => null, 'reason' => null, 'actionUrl' => null])
<x-mail::layout :preview="$preview">
<x-slot:header>
<x-mail::header :url="config('app.url')">
Coresmith
</x-mail::header>
</x-slot:header>

{!! $slot !!}

<x-slot:footer>
<x-mail::footer :reason="$reason" :action-url="$actionUrl" />
</x-slot:footer>
</x-mail::layout>

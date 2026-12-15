@props(['preview' => null, 'trail' => null, 'headline' => null, 'reason' => null, 'actionUrl' => null])
<x-mail::layout :preview="$preview">
<x-slot:header>
<x-mail::header :url="config('app.url')" :trail="$trail" :headline="$headline" />
</x-slot:header>

{!! $slot !!}

<x-slot:footer>
<x-mail::footer :reason="$reason" :action-url="$actionUrl" />
</x-slot:footer>
</x-mail::layout>

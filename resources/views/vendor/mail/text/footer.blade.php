@props(['reason' => null, 'actionUrl' => null])
@if (filled($reason['text'] ?? null))
{{ $reason['text'] }}
@if (filled($reason['url'] ?? null))
{{ $reason['link'] }}: {{ $reason['url'] }}
@endif

@endif
Sent by Coresmith at {{ App\Notifications\Mail\CoresmithMail::host() }}

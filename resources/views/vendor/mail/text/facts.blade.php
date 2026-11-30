@props(['facts' => []])
@foreach ($facts as $fact)
{{ $fact['label'] }}: {{ $fact['value'] }}
@endforeach

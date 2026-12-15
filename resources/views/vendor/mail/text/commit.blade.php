@props(['commit'])
@foreach (['Commit' => $commit['hash'], 'Message' => $commit['message'], 'Author' => $commit['author'], 'Branch' => $commit['branch']] as $label => $value)
@if (filled($value))
{{ $label }}: {{ $value }}
@endif
@endforeach

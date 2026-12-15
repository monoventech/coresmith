@props(['bar'])
@foreach ($bar->text as $line)
{{ $line }}
@endforeach

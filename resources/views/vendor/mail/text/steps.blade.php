@props(['steps' => []])
@foreach ($steps as $step)
{{ $step->label }}: {{ $step->status }}
@endforeach

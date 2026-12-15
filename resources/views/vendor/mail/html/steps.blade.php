@props(['steps' => []])
@php($columns = count($steps) > 6 ? intdiv(count($steps) + 1, 2) : max(1, count($steps)))
<x-mail::row>
<table class="steps" width="100%" cellpadding="0" cellspacing="0" role="presentation">
@foreach (array_chunk($steps, $columns) as $line)
<tr>
@foreach ($line as $step)
@if (!$loop->first)
<td class="between" width="6">&nbsp;</td>
@endif
<td class="step{{ $loop->parent->first ? '' : ' step-below' }}" width="{{ App\Notifications\Mail\CoresmithMail::columnWidth($columns, 6) }}" valign="top">
<div class="fill fill-{{ $step->fill->value }}">&nbsp;</div>
<p class="step-name{{ $step->fill === App\Notifications\Mail\Fill::Empty ? ' quiet' : '' }}">{{ $step->label }}</p>
<p class="step-status{{ $step->fill === App\Notifications\Mail\Fill::Danger ? ' failed' : '' }}">{{ $step->status }}</p>
</td>
@endforeach
</tr>
@endforeach
</table>
</x-mail::row>

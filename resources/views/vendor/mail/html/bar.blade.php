@props(['bar'])
<x-mail::row>
<p class="bar-summary">{{ $bar->summary }}</p>
<table class="bar" width="100%" cellpadding="0" cellspacing="0" role="presentation" aria-hidden="true">
<tr>
@foreach ($bar->segments as $fill)
@if (!$loop->first)
<td class="{{ count($bar->segments) > 20 ? 'gap' : 'gap gap-wide' }}">&nbsp;</td>
@endif
<td class="segment" width="{{ App\Notifications\Mail\CoresmithMail::columnWidth(count($bar->segments), count($bar->segments) > 20 ? 4 : 6) }}"><div class="fill fill-{{ $fill->value }}">&nbsp;</div></td>
@endforeach
</tr>
</table>
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td valign="top"><p class="note">{{ $bar->left }}</p></td>
@if (filled($bar->right))
<td valign="top" align="right"><p class="note note-right">{{ $bar->right }}</p></td>
@endif
</tr>
</table>
<p class="note note-key">{{ $bar->key }}</p>
</x-mail::row>

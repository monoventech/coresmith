@props(['reason' => null, 'actionUrl' => null])
<tr>
<td class="footer">
@if (filled($reason['text'] ?? null))
<p>{{ $reason['text'] }}</p>
@if (filled($reason['url'] ?? null))
<p><a href="{{ $reason['url'] }}">{{ $reason['link'] }}</a></p>
@endif
@endif
@if (filled($actionUrl))
<p class="{{ filled($reason['text'] ?? null) ? 'gap-above' : '' }}">If the button doesn't work, paste this link into your browser:</p>
<p class="plain-link"><a href="{{ $actionUrl }}">{{ str_replace(['mailto:', 'tel:'], '', $actionUrl) }}</a></p>
@endif
<p class="{{ filled($reason['text'] ?? null) || filled($actionUrl) ? 'gap-above' : '' }}">Sent by Coresmith at {{ App\Notifications\Mail\CoresmithMail::host() }}</p>
</td>
</tr>

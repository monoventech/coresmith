@props(['reason' => null, 'actionUrl' => null])
<tr>
<td class="footer">
@if (filled($actionUrl))
<p>If the button doesn't work, paste this link into your browser:</p>
<p class="plain-link"><a href="{{ $actionUrl }}">{{ str_replace(['mailto:', 'tel:'], '', $actionUrl) }}</a></p>
@endif
@if (filled($reason['text'] ?? null))
<p class="{{ filled($actionUrl) ? 'gap' : '' }}">{{ $reason['text'] }}</p>
@if (filled($reason['url'] ?? null))
<p><a href="{{ $reason['url'] }}">{{ $reason['link'] }}</a></p>
@endif
@endif
<p class="gap">Sent by Coresmith at {{ App\Notifications\Mail\CoresmithMail::host() }}</p>
</td>
</tr>

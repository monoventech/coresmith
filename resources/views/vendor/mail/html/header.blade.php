@props(['url'])
<tr>
<td class="brand">
<a href="{{ $url }}">
<img class="logo-light" src="{{ asset('coresmith-email-lockup-light.png') }}" width="180" height="46" alt="{{ trim(strip_tags($slot)) }}" style="display: block; width: 180px; height: auto; border: 0;">
<!--[if !mso]><!--><img class="logo-dark" src="{{ asset('coresmith-email-lockup-dark.png') }}" width="180" height="46" alt="{{ trim(strip_tags($slot)) }}" style="display: none; width: 180px; height: auto; max-height: 0; border: 0;"><!--<![endif]-->
</a>
</td>
</tr>

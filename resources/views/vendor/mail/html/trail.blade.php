@props(['tone' => 'neutral', 'crumbs' => []])
<p class="trail"><span class="dot dot-{{ $tone }}"></span>{{ implode(' / ', $crumbs) }}</p>

@php($label = ['complete' => 'Complete', 'partial' => 'Incomplete', 'empty' => 'Not started'][$status])
<span class="portal-dot is-{{ $status }}" aria-hidden="true"></span><span class="sr-only">{{ $label }}</span>

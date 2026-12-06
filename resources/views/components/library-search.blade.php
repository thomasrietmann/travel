@props(['id', 'label', 'placeholder', 'value'])
<label for="{{ $id }}">{{ $label }}</label>
<div class="search-row">
    <div class="search-field"><x-ui-icon name="search"/><input type="search" id="{{ $id }}" name="q" value="{{ $value }}" placeholder="{{ $placeholder }}"></div>
    <button class="ui-secondary">Suchen</button>
</div>

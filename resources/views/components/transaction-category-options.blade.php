@props(['categories'])
@foreach ($categories as $parent)
    <option value="{{ $parent->id }}">{{ $parent->name }}</option>
    @if ($parent->children->isNotEmpty())
        <optgroup label="{{ $parent->name }}">
            @foreach ($parent->children as $child)
                <option value="{{ $child->id }}">{{ $child->name }}</option>
            @endforeach
        </optgroup>
    @endif
@endforeach

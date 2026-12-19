@props(['categories', 'selected' => null])
@foreach ($categories as $parent)
    <option value="{{ $parent->id }}" @selected($selected === $parent->id)>{{ $parent->name }}</option>
    @if ($parent->children->isNotEmpty())
        <optgroup label="{{ $parent->name }} subcategories">
            @foreach ($parent->children as $child)
                <option value="{{ $child->id }}" @selected($selected === $child->id)>{{ $child->name }}</option>
            @endforeach
        </optgroup>
    @endif
@endforeach

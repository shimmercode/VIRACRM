{{--
    Recursive folder tree. Separate partial because Blade has no recursion, and
    a closure that calls itself needs `@include` with the same variable name.
--}}
<ul class="v-ws-tree">
    @foreach ($nodes as $node)
        <li class="v-ws-tree__node">
            <a href="{{ route('workspace.index', ['workspace' => $workspace->id, 'folder' => $node['id']]) }}"
               class="v-ws-tree__link {{ ($current ?? null) === $node['id'] ? 'is-active' : '' }}"
               @if (($current ?? null) === $node['id']) aria-current="page" @endif>
                <x-icon name="folder" :size="16" />
                <span>{{ $node['name'] }}</span>
            </a>

            @if ($node['children'] !== [])
                @include('workspace._tree', ['nodes' => $node['children']])
            @endif
        </li>
    @endforeach
</ul>

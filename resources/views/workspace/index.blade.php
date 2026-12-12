@extends('layouts.app')

@section('title', $workspace->name)

{{--
    REQ-16.02 — the File Explorer.

    WHAT IS HERE AND WHY IT IS SHAPED THIS WAY
    ------------------------------------------
    Folder Tree | Breadcrumb | Grid/List | Drag & Drop | Upload | Delete.

    Every interactive control is rendered ONLY when the matching capability came
    back from the server, and every one of them is re-checked server-side anyway.
    Hiding a button is a courtesy to the user, never a control: the route
    middleware and the per-node check in the controller are what refuse.

    DRAG AND DROP IS NOT DECORATION. `dragstart` carries the file uuid, `drop`
    issues the real PATCH /move, and a refused move is reported and the row snaps
    back to where it was. The previous implementation changed `folder_id` only in
    the DOM, which looks identical on screen and means the file never moved.
--}}

@section('content')
    <header class="v-pagehead">
        <div class="v-pagehead__text">
            <h1 class="v-pagehead__title">{{ $workspace->name }}</h1>
            <p class="v-pagehead__desc">
                {{ \App\Support\Money::toPersianDigits((string) $files->count()) }}
                فایل و {{ \App\Support\Money::toPersianDigits((string) $folders->count()) }} پوشه در این محل.
            </p>
        </div>
    </header>

    {{-- Breadcrumb. The workspace itself is the first crumb, always. --}}
    <nav class="v-ws-crumbs" aria-label="مسیر پوشه">
        <a href="{{ route('workspace.index', ['workspace' => $workspace->id]) }}"
           class="v-ws-crumbs__item">
            <x-icon name="folder" :size="15" /> {{ $workspace->name }}
        </a>

        @foreach ($breadcrumb as $crumb)
            <span class="v-ws-crumbs__sep" aria-hidden="true">/</span>
            <a href="{{ route('workspace.index', ['workspace' => $workspace->id, 'folder' => $crumb['id']]) }}"
               class="v-ws-crumbs__item">{{ $crumb['name'] }}</a>
        @endforeach
    </nav>

    <div class="v-ws" data-workspace="{{ $workspace->id }}" data-folder="{{ $folder?->id ?? '' }}">
        {{-- ── Folder tree ─────────────────────────────────────────────── --}}
        <aside class="v-ws__tree" aria-label="درخت پوشه‌ها">
            <h2 class="v-ws__tree-title">پوشه‌ها</h2>

            @if ($tree === [])
                <p class="v-ws__empty">پوشه‌ای وجود ندارد.</p>
            @else
                @include('workspace._tree', ['nodes' => $tree, 'workspace' => $workspace, 'current' => $folder?->id])
            @endif
        </aside>

        {{-- ── Contents ────────────────────────────────────────────────── --}}
        <section class="v-ws__main" aria-label="محتوای پوشه">
            @if ($canUploadHere)
                <form class="v-ws__upload"
                      method="POST"
                      action="{{ route('workspace.store', ['workspace' => $workspace->id]) }}"
                      enctype="multipart/form-data"
                      data-upload>
                    @csrf
                    <input type="hidden" name="folder_id" value="{{ $folder?->id ?? '' }}">
                    <input type="file" name="file" required aria-label="انتخاب فایل برای بارگذاری">
                    <button type="submit" class="v-btn v-btn--primary">
                        <x-icon name="plus" :size="16" /> بارگذاری
                    </button>
                    <progress class="v-ws__progress" value="0" max="100" hidden></progress>
                </form>
            @endif

            @if ($folders->isEmpty() && $files->isEmpty())
                <p class="v-ws__empty">این پوشه خالی است. فایل‌ها را می‌توانید به اینجا بکشید.</p>
            @endif

            <ul class="v-ws__list" data-drop-target>
                @foreach ($folders as $child)
                    <li class="v-ws__row v-ws__row--folder">
                        <a href="{{ route('workspace.index', ['workspace' => $workspace->id, 'folder' => $child->id]) }}"
                           class="v-ws__name">
                            <x-icon name="folder" :size="18" /> {{ $child->name }}
                        </a>
                    </li>
                @endforeach

                @foreach ($files as $file)
                    @php
                        $caps = $folderCapabilities->get($file->folder_id) ?? [];
                        $canMove = in_array(\App\Services\Files\FileCapability::MOVE, $caps, true);
                    @endphp
                    <li class="v-ws__row v-ws__row--file"
                        draggable="{{ $canMove ? 'true' : 'false' }}"
                        data-file="{{ $file->uuid }}"
                        data-movable="{{ $canMove ? '1' : '0' }}">
                        <span class="v-ws__name">
                            <x-icon name="file" :size="18" />
                            {{ $file->name }}

                            {{-- A confidential file is marked in the LISTING, not only
                                 in a details panel: a user scrolling a long list must
                                 be able to see which rows are sensitive. --}}
                            @if ($file->is_confidential)
                                <span class="v-badge v-badge--warning" title="فایل محرمانه">
                                    <x-icon name="lock" :size="12" /> محرمانه
                                </span>
                            @endif
                        </span>

                        <span class="v-ws__meta">
                            <span class="v-ws__version">v{{ \App\Support\Money::toPersianDigits((string) $file->current_version_no) }}</span>
                        </span>

                        <span class="v-ws__actions">
                            <a class="v-btn v-btn--ghost v-btn--sm"
                               href="{{ route('workspace.files.download', ['workspace' => $workspace->id, 'file' => $file->uuid]) }}">
                                <x-icon name="download" :size="15" /> دریافت
                            </a>

                            @if (in_array(\App\Services\Files\FileCapability::DELETE, $caps, true))
                                <form method="POST"
                                      action="{{ route('workspace.files.destroy', ['workspace' => $workspace->id, 'file' => $file->uuid]) }}"
                                      data-delete
                                      data-confirm="این فایل حذف شود؟ این کار بازگشت‌پذیر نیست.">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="v-btn v-btn--danger v-btn--sm">
                                        <x-icon name="trash" :size="15" /> حذف
                                    </button>
                                </form>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>

            <p class="v-ws__status" role="status" aria-live="polite" data-status></p>
        </section>
    </div>
@endsection

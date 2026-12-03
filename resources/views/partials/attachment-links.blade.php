{{--
    One download link per stored attachment.

    The `attachment` column holds a comma-separated list of storage paths (see
    App\Models\Concerns\HasAttachmentList), so a message that arrived carrying
    several files gets several links. The stored basename is random, so the
    extension is shown to say what the file actually is.

    $paths  list<string>  from attachmentPaths()
    $route  string        route name; takes $params plus a trailing index
    $params array         base route params
    $color  string        link colour for the surrounding area
    $label  string        link text
--}}
@if($paths !== [])
    <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--border, #eee);display:flex;flex-direction:column;gap:4px;align-items:flex-start;">
        @foreach($paths as $i => $path)
            <a href="{{ route($route, array_merge($params, ['index' => $i])) }}" style="color:{{ $color }};font-size:12px;text-decoration:none;display:inline-flex;align-items:center;gap:4px;">
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                {{ $label }}@if(count($paths) > 1) {{ $i + 1 }}@endif
                <span style="color:#999;">({{ strtoupper(pathinfo($path, PATHINFO_EXTENSION)) }})</span>
            </a>
        @endforeach
    </div>
@endif

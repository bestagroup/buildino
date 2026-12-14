<div class="admin-steps" tabindex="0" role="region" aria-label="مراحل اجرای نسخه {{ $release->version }}">
    <table>
        <thead><tr><th scope="col">دستور</th><th scope="col">نتیجه</th><th scope="col">توضیحات</th></tr></thead>
        <tbody>
        @foreach($release->steps as $step)
            <tr @if($active?->id === $release->id) data-release-step="{{ $loop->index }}" @endif>
                <th scope="row"><code dir="ltr">{{ $step['command'] }}</code></th>
                <td><span class="admin-state" data-step-status data-state="{{ $step['status'] }}">{{ ['pending'=>'منتظر','running'=>'در حال اجرا','succeeded'=>'✓ موفق','failed'=>'✕ ناموفق'][$step['status']] ?? $step['status'] }}</span></td>
                <td data-step-output>{{ $step['output'] ?: '—' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

@props(['incidents'])

<ul class="mt-3 space-y-2 text-sm text-slate-300">
    @forelse ($incidents as $incident)
        <li><x-exam-incident-entry :incident="$incident" for-student /></li>
    @empty
        <li>Belum ada peringatan atau tindakan pengawasan.</li>
    @endforelse
</ul>

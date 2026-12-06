<x-app-layout :assets="$assets ?? []">
<main class="content-inner container-fluid" style="max-width:760px">
    <a href="{{ route('admin.vendors.index') }}">← All vendors</a>
    <h4 class="mt-3">Set shop location: {{ $vendor->restaurant_name }}</h4>
    <p class="text-muted">Shop #{{ $vendor->shop_id }} · {{ $vendor->city }}. Choose the shop entrance used for nearby search and pickup.</p>
    @if(session('location_saved'))<p class="alert alert-success" role="status">{{ session('location_saved') }}</p>@endif
    <section class="card card-body">
        <form id="place-search" data-api="{{ url('/api/location') }}">
            <label for="place-query">Search Google Places</label>
            <div class="input-group"><input class="form-control" id="place-query" minlength="2" maxlength="160" required placeholder="Shop name, street and city"><button class="btn btn-outline-primary">Search</button></div>
        </form>
        <div id="place-results" class="list-group my-2"></div>
        <p id="lookup-status" role="status" class="small text-muted"></p>
        <form method="POST" action="{{ route('admin.vendors.location.update', $vendor) }}">
            @csrf @method('PUT')
            <p>Or enter the coordinates from Google Maps:</p>
            <div class="row">
            @foreach(['latitude' => 90, 'longitude' => 180] as $field => $limit)
                <div class="col-sm-6 mb-2"><label for="{{ $field }}">{{ ucfirst($field) }}</label>
                    <input class="form-control" type="number" step="any" min="-{{ $limit }}" max="{{ $limit }}" id="{{ $field }}" name="{{ $field }}" required value="{{ old($field, $vendor->{$field}) }}">
                    @error($field)<small class="text-danger">{{ $message }}</small>@enderror
                </div>
            @endforeach
            </div>
            <a id="pin-preview" hidden target="_blank" rel="noopener noreferrer">Preview pin in Google Maps ↗</a>
            <div class="mt-3"><button class="btn btn-primary" id="save-pin">Save shop location</button></div>
        </form>
    </section>
</main>
@push('scripts')
<script>
(() => {
    const el = id => document.getElementById(id);
    const search = el('place-search'), query = el('place-query'), results = el('place-results'), status = el('lookup-status');
    const lat = el('latitude'), lng = el('longitude'), preview = el('pin-preview'), save = el('save-pin');
    let version = 0, token;
    function reset() { version++; results.replaceChildren(); status.textContent = ''; save.disabled = false; }
    function refreshPreview() {
        preview.hidden = !(lat.validity.valid && lng.validity.valid);
        if (!preview.hidden) preview.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(lat.value + ',' + lng.value);
    }
    for (const input of [lat, lng]) input.addEventListener('input', () => { reset(); refreshPreview(); });
    query.addEventListener('input', reset);
    refreshPreview();
    async function lookup(endpoint, params) {
        const res = await fetch(search.dataset.api + '/' + endpoint + '?' + new URLSearchParams({...params, session_token: token}), {headers:{Accept:'application/json'}});
        if (!res.ok) throw Error();
        const data = await res.json();
        if (!data.status) throw Error();
        return data;
    }
    search.addEventListener('submit', async event => {
        event.preventDefault(); reset();
        const id = version;
        status.textContent = 'Searching…';
        try {
            token = crypto.randomUUID();
            const data = await lookup('autocomplete', {input: query.value.trim()});
            if (id !== version) return;
            status.textContent = data.predictions.length ? 'Select the matching place.' : 'No matches. Try another search or enter coordinates.';
            for (const p of data.predictions) {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'list-group-item list-group-item-action'; button.textContent = p.description || p.main_text;
                button.onclick = async () => {
                    reset(); const selection = version; save.disabled = true; status.textContent = 'Getting coordinates…';
                    try {
                        const place = await lookup('details', {place_id: p.place_id});
                        if (selection !== version) return;
                        if (!Number.isFinite(place.lat) || !Number.isFinite(place.lng) || Math.abs(place.lat)>90 || Math.abs(place.lng)>180) throw Error();
                        lat.value = place.lat.toFixed(7); lng.value = place.lng.toFixed(7); refreshPreview();
                        status.textContent = 'Selected: ' + (place.formatted_address || p.description) + '. Review the pin before saving.';
                    } catch { if (selection === version) status.textContent = 'Could not load this place. Coordinates unchanged; retry or enter them manually.'; }
                    finally { if (selection === version) save.disabled = false; }
                };
                results.append(button);
            }
        } catch { if (id === version) status.textContent = 'Google search unavailable. Retry or enter the coordinates manually.'; }
    });
})();
</script>
@endpush
</x-app-layout>

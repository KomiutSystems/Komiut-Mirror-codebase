@php
    $live = is_array($track) && ($track['status'] ?? null) === 'live';
    $words = ['requested' => 'Finding a rider', 'accepted' => 'Rider on the way to pickup', 'arrived' => 'Rider at pickup', 'in_progress' => 'On the trip'];
    $place = fn (array $p): string => $p['address'] ?? (number_format((float) $p['lat'], 5).', '.number_format((float) $p['lng'], 5));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
@if ($live)
<meta http-equiv="refresh" content="10">
@endif
<title>{{ $brandName }} trip</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:0;padding:24px;color:#111;background:#f6f6f6}
main{max-width:480px;margin:0 auto;background:#fff;border-radius:12px;padding:20px}
h1{font-size:20px;margin:0 0 12px}
p{margin:6px 0}
.muted{color:#666;font-size:14px}
.status{font-size:18px;font-weight:600;margin:12px 0}
a{color:#0a58ca}
</style>
</head>
<body>
<main>
<h1>{{ $brandName }}</h1>
@if ($track === null)
    <p>This link is not valid.</p>
@elseif (! $live)
    <p>This trip has ended.</p>
@else
    <p class="status">{{ $words[$track['ride_status']] ?? 'On the trip' }}</p>
    @if ($track['rider'] !== null)
        <p>Rider: {{ $track['rider']['first_name'] ?? 'Your rider' }}</p>
        <p>Plate: {{ $track['rider']['plate'] }}</p>
        <p>Bike: {{ trim(implode(' ', array_filter([$track['rider']['bike']['color'] ?? null, $track['rider']['bike']['make'] ?? null, $track['rider']['bike']['model'] ?? null]))) }}</p>
    @endif
    <p>From: {{ $place($track['pickup']) }}</p>
    <p>To: {{ $place($track['dropoff']) }}</p>
    @if ($track['position'] !== null)
        <p class="muted">Last seen {{ \Illuminate\Support\Carbon::parse($track['position']['recorded_at'])->setTimezone('Africa/Nairobi')->format('H:i:s') }} (Nairobi)</p>
        <p><a href="https://www.google.com/maps?q={{ $track['position']['lat'] }},{{ $track['position']['lng'] }}" rel="noreferrer noopener" target="_blank">Open on the map</a></p>
    @endif
    <p class="muted">This page refreshes every 10 seconds.</p>
@endif
</main>
</body>
</html>

<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>KLASSCI — Réserver une démonstration / Book a demo</title>
<style nonce="{{ $nonce }}">
*{box-sizing:border-box}body{margin:0;background:#f6f4f0;color:#152235;font:16px/1.6 system-ui,sans-serif}main{max-width:680px;margin:5vh auto;padding:24px}article{background:#fff;border:1px solid #d4dbe4;border-radius:16px;padding:clamp(18px,5vw,40px)}header{color:#0453cb;font-weight:750;letter-spacing:.08em}h1{font-size:clamp(1.6rem,5vw,2.4rem);line-height:1.2;margin:16px 0}h2{font-size:1.15rem}p{margin:12px 0}button,input{font:inherit}button{border:0;background:#0453cb;color:#fff;border-radius:8px;min-height:48px;width:100%;padding:12px;cursor:pointer;font-weight:650;margin-top:20px}button:focus-visible,input:focus-visible{outline:3px solid #0453cb;outline-offset:3px}label{display:block}input[type=text]{width:100%;padding:12px;border:1px solid #64748b;border-radius:8px}fieldset{border:0;padding:0;margin:16px 0}legend{font-weight:650}label.slot{border:1px solid #cbd5e1;border-radius:8px;padding:12px;margin:8px 0;display:flex;gap:12px;align-items:center;min-height:48px}.muted{color:#475569;font-size:.95rem}.notice{padding:14px;border:1px solid #cbd5e1;border-radius:8px;overflow-wrap:anywhere}.error{color:#8b1e28}
</style>
</head>
<body><main><article>
<header>KLASSCI · DÉMONSTRATION</header>
<h1>Choisissez votre créneau</h1><p lang="en" class="muted">Choose your demonstration time.</p>
<p>15 minutes · Heure d’Abidjan (UTC)</p>
@if ($error)<p role="alert" class="notice error">{{ $error }}</p>@endif
@if (!$enabled)
<p>La réservation en ligne est indisponible. Contactez votre interlocuteur KLASSCI.</p><p lang="en">Online booking is unavailable. Contact your KLASSCI representative.</p>
@elseif ($confirmed)
<div role="status" class="notice"><h2>Rendez-vous enregistré / Appointment booked</h2><p>{{ $confirmed }} (UTC)</p><p>Notre équipe vous communiquera les modalités de connexion. / Our team will share connection details.</p></div>
@elseif (is_array($slots) && count($slots)>0)
<form method="post" action="/reservation-demonstration">
@csrf
<input type="hidden" name="operation" value="book"><input type="hidden" name="token" value="{{ $token }}">
<fieldset><legend>Créneaux disponibles / Available times</legend>
@foreach ($slots as $id=>$label)
<label class="slot"><input type="radio" name="slot" value="{{ $id }}" required> {{ $label }}</label>
@endforeach
</fieldset><button type="submit">Confirmer / Confirm</button>
</form>
@else
@if (is_array($slots))<p>Aucun créneau disponible. Réessayez plus tard ou contactez votre interlocuteur. / No available times.</p>@endif
<form method="post" action="/reservation-demonstration">
@csrf
<input type="hidden" name="operation" value="slots">
<label for="token">Code d’invitation / Invitation code</label>
<input id="token" name="token" type="text" value="{{ $token }}" required maxlength="64" minlength="64" autocomplete="off" autocapitalize="none" spellcheck="false">
<button type="submit">Voir les créneaux / See available times</button>
</form>
<script nonce="{{ $nonce }}">
(function(){const token=location.hash.slice(1);if(/^[a-f0-9]{64}$/.test(token)){document.getElementById('token').value=token;}if(location.hash)history.replaceState(null,'',location.pathname);})();
</script>
@endif
</article></main></body></html>

<?php
namespace App\Http\Controllers;
use App\Services\Saas\DemoInvitation;
use App\Services\Saas\DemoScheduling;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
final class DemoInvitationController
{
    private function page(array $data=[],int $status=200):Response{
        $nonce=bin2hex(random_bytes(16));
        return response()->view('acquisition.booking',['nonce'=>$nonce,'enabled'=>DemoInvitation::enabled(),'token'=>'','slots'=>null,'confirmed'=>null,'error'=>null,...$data],$status)
            ->header('Cache-Control','no-store, private')
            ->header('Referrer-Policy','no-referrer')
            ->header('X-Robots-Tag','noindex, nofollow, noarchive')
            ->header('X-Content-Type-Options','nosniff')
            ->header('Content-Security-Policy',"default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    }
    public function show():Response{return $this->page([],DemoInvitation::enabled()?200:503);}
    public function submit(Request $request):Response{
        if(!DemoInvitation::enabled())return $this->page([],503);
        if(strlen($request->getContent())>4096)return $this->page(['error'=>'Demande invalide / Invalid request'],413);
        $token=$request->input('token');$action=$request->input('operation');$slot=$request->input('slot');
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!in_array($action,['slots','book'],true))return $this->page(['error'=>'Invitation indisponible / Invitation unavailable'],422);
        try{
            if($action==='slots')return $this->page(['token'=>$token,'slots'=>app(DemoInvitation::class)->slots($token)]);
            if(!is_string($slot)||!preg_match('/^[a-f0-9-]{36}$/D',$slot))return $this->page(['error'=>'Créneau invalide / Invalid slot'],422);
            return $this->page(['confirmed'=>app(DemoScheduling::class)->bookInvited($token,$slot)['label']]);
        }catch(ValidationException|ModelNotFoundException){
            return $this->page(['error'=>'Invitation ou créneau indisponible. Si vous avez déjà réservé, contactez notre équipe. / Invitation or time unavailable. If already booked, contact our team.'],422);
        }
    }
}

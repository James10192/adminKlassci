<?php
namespace App\Http\Controllers\API;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class AcquisitionLeadController
{
    public function __invoke(Request $request): JsonResponse
    {
        $reply = static fn (array $data, int $status) => response()->json($data, $status)->header('Cache-Control','no-store');
        $token = (string) config('acquisition.token');
        if (! config('acquisition.enabled') || strlen($token) < 32) {
            return $reply(['error'=>'unavailable'],503);
        }
        if (! hash_equals($token,(string) $request->bearerToken())) {
            return $reply(['error'=>'unauthorized'],401);
        }
        if (! $request->isJson()) return $reply(['error'=>'unsupported_media_type'],415);
        if (strlen($request->getContent()) > 8192) return $reply(['error'=>'too_large'],413);
        $v = Validator::make(['request_key'=>$request->header('Idempotency-Key')],['request_key'=>'required|uuid']);
        if ($v->fails()) return $reply(['error'=>'invalid_request'],422);
        $key = strtolower($v->validated()['request_key']);
        $validator = Validator::make($request->json()->all(),[
            'product'=>['required',Rule::in(['universite','grande-ecole','college','lms','autre'])],
            'school'=>'required|string|min:2|max:160',
            'name'=>'required|string|min:2|max:120',
            'email'=>'required|email:rfc|max:254',
            'role'=>['required',Rule::in(['direction','administration','finance','enseignant','formateur','autre'])],
            'size'=>['required',Rule::in(['1-100','101-500','501-2000','2001+','unknown'])],
            'needs'=>['required','array','min:1','max:6'],
            'needs.*'=>['distinct',Rule::in(['finance','scolarite','gouvernance','communication','lms','autre'])],
            'locale'=>['required',Rule::in(['fr','en'])],
            'consent'=>'required|accepted',
        ]);
        if ($validator->fails()) return $reply(['error'=>'invalid_request'],422);
        $payload=$validator->validated();
        $payload['consent']=true;
        $payload['email']=strtolower(trim($payload['email']));
        $payload['school']=trim($payload['school']);
        $payload['name']=trim($payload['name']);
        sort($payload['needs']);
        ksort($payload);
        $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $digest=hash_hmac('sha256',$json,(string) config('app.key'));
        $existing=DB::table('acquisition_leads')->where('request_key',$key)->first();
        if (! $existing) {
            $id=(string) Str::uuid();
            try {
                DB::transaction(function() use ($id,$key,$digest,$payload,$json) {
                DB::table('acquisition_leads')->insert([
                    'id'=>$id,'request_key'=>$key,'payload_digest'=>$digest,
                    'product'=>$payload['product'],'status'=>'requested',
                    'contact_payload'=>Crypt::encryptString($json),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                \App\Services\Saas\AcquisitionOutbox::enqueue($id,'requested','request:'.$id);
                });
                return $reply(['id'=>$id,'status'=>'requested'],201);
            } catch (UniqueConstraintViolationException) {
                $existing=DB::table('acquisition_leads')->where('request_key',$key)->first();
            }
        }
        if (! $existing || ! hash_equals($existing->payload_digest,$digest)) {
            return $reply(['error'=>'idempotency_conflict'],409);
        }
        return $reply(['id'=>$existing->id,'status'=>'requested'],200);
    }
}

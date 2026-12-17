<?php
declare(strict_types=1);
namespace App\Security;
use App\Service\AuditLogger;
use App\Service\TwoFactorService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
final class LoginAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;
    public function __construct(private UrlGeneratorInterface $urls,private Connection $db,private TwoFactorService $twoFactor,private AuditLogger $audit,private UserPasswordHasherInterface $passwordHasher) {}
    public function supports(Request $request): bool { return $request->isMethod('POST') && $request->attributes->get('_route')==='app_login'; }
    public function authenticate(Request $request): Passport
    {
        $email=mb_strtolower(trim((string)$request->request->get('email','')));$password=(string)$request->request->get('password','');$otp=(string)$request->request->get('otp','');$csrf=(string)$request->request->get('_csrf_token','');
        $verify=function(array $credentials,UserInterface $user): bool {
            if(!$user instanceof User || !$this->passwordHasher->isPasswordValid($user,(string)$credentials[0]))return false; $code=(string)$credentials[1];
            return $this->db->transactional(function()use($user,$code):bool{
                $row=$this->db->fetchAssociative('SELECT totp_secret,totp_enabled,totp_last_step,recovery_codes FROM app_user WHERE id=? FOR UPDATE',[$user->id]);
                if(!$row||(int)$row['totp_enabled']!==1)return true;
                $plain='';try{$plain=$this->twoFactor->decrypt((string)$row['totp_secret']);}catch(\Throwable){throw new BadCredentialsException('Invalid credentials.');}
                $step=$this->twoFactor->matchingStep($plain,$code,$row['totp_last_step']!==null?(int)$row['totp_last_step']:null);
                if($step!==null){$this->db->update('app_user',['totp_last_step'=>$step],['id'=>$user->id]);return true;}
                $codes=json_decode((string)$row['recovery_codes'],true)?:[];$index=$this->twoFactor->recoveryIndex($code,$codes);if($index===null)throw new BadCredentialsException('Invalid credentials.');array_splice($codes,$index,1);$this->db->update('app_user',['recovery_codes'=>json_encode(array_values($codes),JSON_THROW_ON_ERROR)],['id'=>$user->id]);$this->audit->log('auth.recovery_code_used',$user); return true;
            });
        };
        return new Passport(new UserBadge($email),new CustomCredentials($verify,[$password,$otp]),[new CsrfTokenBadge('authenticate',$csrf)]);
    }
    public function onAuthenticationSuccess(Request $request,\Symfony\Component\Security\Core\Authentication\Token\TokenInterface $token,string $firewallName):?Response
    {
        $target=$this->getTargetPath($request->getSession(),$firewallName);return new RedirectResponse($target?:$this->urls->generate('app_dashboard'));
    }
    public function onAuthenticationFailure(Request $request,\Symfony\Component\Security\Core\Exception\AuthenticationException $exception):Response { return new RedirectResponse($this->getLoginUrl($request)); }
    protected function getLoginUrl(Request $request):string { return $this->urls->generate('app_login'); }
}

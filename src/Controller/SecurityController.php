<?php
declare(strict_types=1);
namespace App\Controller;
use App\Security\User;
use App\Service\Access;
use App\Service\AuditLogger;
use App\Service\TwoFactorService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityController extends AbstractController
{
 public function __construct(private Connection $db,private Access $access,private TwoFactorService $twoFactor,private AuditLogger $audit){}
 private function user():User{$u=$this->getUser();if(!$u instanceof User)throw $this->createAccessDeniedException();return $u;}
 private function validPassword(User $u,Request $r,UserPasswordHasherInterface $hasher):bool{return $hasher->isPasswordValid($u,(string)$r->request->get('current_password',''));}
 private function categories(User $u):array{if($u->admin)return $this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=0 ORDER BY position,id');return $this->db->fetchAllAssociative("SELECT c.* FROM category c JOIN category_grant g ON g.category_id=c.id WHERE g.user_id=? AND JSON_CONTAINS(g.permissions, JSON_QUOTE('read')) ORDER BY c.position,c.id",[$u->id]);}
 #[Route('/security',name:'app_security',methods:['GET','POST'])]
 public function settings(Request $r,UserPasswordHasherInterface $hasher):Response
 {
  $u=$this->user();$row=$this->db->fetchAssociative('SELECT totp_enabled FROM app_user WHERE id=?',[$u->id]);$enabled=(bool)($row['totp_enabled']??false);$session=$r->getSession();$pending=$session->get('totp_setup_secret');$action=(string)$r->request->get('action');
  if($r->isMethod('POST')){
   if(!$this->isCsrfTokenValid('security-'.$action,(string)$r->request->get('_token')))throw $this->createAccessDeniedException();
   if(!$this->validPassword($u,$r,$hasher)){$this->addFlash('error','Mot de passe incorrect.');return $this->redirectToRoute('app_security');}
   if($action==='password'){if($enabled&&!$this->checkOtp($u,(string)$r->request->get('code'))){$this->addFlash('error','Code TOTP incorrect ou déjà utilisé.');return $this->redirectToRoute('app_security');}$new=(string)$r->request->get('new_password','');if(mb_strlen($new)<14||mb_strlen($new)>128||$new!==$r->request->get('confirm_password')){$this->addFlash('error','Le mot de passe doit faire 14 à 128 caractères et correspondre à la confirmation.');return $this->redirectToRoute('app_security');}$this->db->executeStatement('UPDATE app_user SET password=?,session_version=session_version+1 WHERE id=?',[$hasher->hashPassword($u,$new),$u->id]);$this->audit->log('security.password_changed',$u);$session->invalidate();return $this->redirectToRoute('app_login');}
   if($action==='logout_all'){if($enabled&&!$this->checkOtp($u,(string)$r->request->get('code'))){$this->addFlash('error','Code TOTP incorrect ou déjà utilisé.');return $this->redirectToRoute('app_security');}$this->db->executeStatement('UPDATE app_user SET session_version=session_version+1 WHERE id=?',[$u->id]);$this->audit->log('security.sessions_revoked',$u);$session->invalidate();return $this->redirectToRoute('app_login');}
   if($action==='start'&&!$enabled){$pending=$this->twoFactor->newSecret();$session->set('totp_setup_secret',$pending);$this->audit->log('security.totp_setup_started',$u);}
   elseif($action==='confirm'&&!$enabled&&is_string($pending)){$step=$this->twoFactor->matchingStep($pending,(string)$r->request->get('code'));if($step===null){$this->addFlash('error','Code de vérification incorrect.');}else{$codes=$this->twoFactor->newRecoveryCodes();$this->db->update('app_user',['totp_secret'=>$this->twoFactor->encrypt($pending),'totp_enabled'=>1,'totp_last_step'=>$step,'recovery_codes'=>json_encode($codes['hashes'],JSON_THROW_ON_ERROR)],['id'=>$u->id]);$enabled=true;$session->remove('totp_setup_secret');$session->migrate(true);$session->getFlashBag()->add('recovery_codes',$codes['plain']);$this->audit->log('security.totp_enabled',$u);return $this->redirectToRoute('app_security');}}
   elseif($action==='disable'&&$enabled){if(!$this->checkOtp($u,(string)$r->request->get('code'))){$this->addFlash('error','Code TOTP incorrect ou déjà utilisé.');}else{$this->db->update('app_user',['totp_secret'=>null,'totp_enabled'=>0,'totp_last_step'=>null,'recovery_codes'=>null],['id'=>$u->id]);$enabled=false;$session->migrate(true);$this->audit->log('security.totp_disabled',$u);$this->addFlash('success','Authentification à deux facteurs désactivée.');return $this->redirectToRoute('app_security');}}
   elseif($action==='recovery'&&$enabled){if(!$this->checkOtp($u,(string)$r->request->get('code'))){$this->addFlash('error','Code TOTP incorrect ou déjà utilisé.');}else{$codes=$this->twoFactor->newRecoveryCodes();$this->db->update('app_user',['recovery_codes'=>json_encode($codes['hashes'],JSON_THROW_ON_ERROR)],['id'=>$u->id]);$session->getFlashBag()->add('recovery_codes',$codes['plain']);$this->audit->log('security.recovery_codes_regenerated',$u);return $this->redirectToRoute('app_security');}}
   return $this->redirectToRoute('app_security');
  }
  $categories=$this->categories($u);return $this->render('app/security.html.twig',['categories'=>$categories,'enabled'=>$enabled,'pending'=>$pending,'provisioningUri'=>$pending?$this->twoFactor->provisioningUri($u->email,$pending):null]);
 }
 private function checkOtp(User $u,string $code):bool
 {
  return $this->db->transactional(function()use($u,$code):bool{$row=$this->db->fetchAssociative('SELECT totp_secret,totp_last_step FROM app_user WHERE id=? FOR UPDATE',[$u->id]);if(!$row||!$row['totp_secret'])return false;try{$secret=$this->twoFactor->decrypt($row['totp_secret']);}catch(\Throwable){return false;}$step=$this->twoFactor->matchingStep($secret,$code,$row['totp_last_step']!==null?(int)$row['totp_last_step']:null);if($step===null)return false;$this->db->update('app_user',['totp_last_step'=>$step],['id'=>$u->id]);return true;});
 }
}

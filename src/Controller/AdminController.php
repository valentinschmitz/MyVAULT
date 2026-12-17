<?php
declare(strict_types=1);
namespace App\Controller;
use App\Security\User;
use App\Service\AuditLogger;
use App\Service\Access;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[Route('/admin')]
final class AdminController extends AbstractController
{
    public function __construct(private Connection $db,private AuditLogger $audit,private Access $access) {}
    private function admin(): User { $u=$this->getUser(); if (!$u instanceof User || !$u->admin) throw $this->createAccessDeniedException(); return $u; }
    #[Route('/categories/archived',name:'admin_archived_categories',methods:['GET'])]
    public function archivedCategories():Response
    {
        $u=$this->admin();return $this->render('admin/archived_categories.html.twig',['categories'=>$this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=0 ORDER BY position,id'),'archived'=>$this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=1 ORDER BY name'),'actor'=>$u]);
    }
    #[Route('/category/{id}/restore',name:'admin_restore_category',methods:['POST'])]
    public function restoreCategory(int $id,Request $r):Response
    {
        $u=$this->admin();if(!$this->isCsrfTokenValid('restore-category-'.$id,(string)$r->request->get('_token')))throw $this->createAccessDeniedException();$this->db->update('category',['is_archived'=>0],['id'=>$id]);$this->audit->log('category.restored',$u,['category_id'=>$id]);$this->addFlash('success','Projet restauré.');return $this->redirectToRoute('admin_archived_categories');
    }
    #[Route('/category/{id}/permissions',name:'admin_category_permissions',methods:['GET','POST'])]
    public function categoryPermissions(int $id,Request $r):Response
    {
        $u=$this->getUser();if(!$u instanceof User)throw $this->createAccessDeniedException();$category=$this->db->fetchAssociative('SELECT * FROM category WHERE id=?',[$id]);if(!$category)throw $this->createNotFoundException();$isAdmin=$u->admin;if(!$isAdmin)$this->access->require($u,$id,'manage');
        if($r->isMethod('POST')){$target=(int)$r->request->get('user_id');if($target===$u->id)throw $this->createAccessDeniedException('Impossible de modifier ses propres droits.');$user=$this->db->fetchAssociative('SELECT id,is_admin FROM app_user WHERE id=?',[$target]);if(!$user||$user['is_admin'])throw $this->createAccessDeniedException();if(!$this->isCsrfTokenValid('manage-category-'.$id.'-'.$target,(string)$r->request->get('_token')))throw $this->createAccessDeniedException();$allowed=$isAdmin?['read','create','edit','delete','download','manage']:['read','create','edit','delete','download'];$permissions=array_values(array_intersect((array)($r->request->all()['permissions']??[]),$allowed));$this->db->transactional(function()use($target,$id,$permissions):void{$this->db->delete('category_grant',['user_id'=>$target,'category_id'=>$id]);if($permissions)$this->db->insert('category_grant',['user_id'=>$target,'category_id'=>$id,'permissions'=>json_encode($permissions,JSON_THROW_ON_ERROR)]);});$this->audit->log('user.category_permissions_changed',$u,['user_id'=>$target,'category_id'=>$id]);$this->addFlash('success','Droits de catégorie mis à jour.');return $this->redirectToRoute('admin_category_permissions',['id'=>$id]);}
        $users=$this->db->fetchAllAssociative('SELECT id,email,display_name,active FROM app_user WHERE is_admin=0 ORDER BY display_name');foreach($users as &$user){$raw=$this->db->fetchOne('SELECT permissions FROM category_grant WHERE user_id=? AND category_id=?',[$user['id'],$id]);$user['permissions']=json_decode((string)$raw,true)?:[];}unset($user);$sidebar=$isAdmin?$this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=0 ORDER BY position,id'):$this->db->fetchAllAssociative("SELECT c.* FROM category c JOIN category_grant g ON g.category_id=c.id WHERE g.user_id=? AND JSON_CONTAINS(g.permissions,JSON_QUOTE('read')) ORDER BY c.position,c.id",[$u->id]);
        return $this->render('admin/category_permissions.html.twig',['categories'=>$sidebar,'category'=>$category,'users'=>$users,'isAdmin'=>$isAdmin]);
    }

    #[Route('/audit',name:'admin_audit',methods:['GET'])]
    public function audit(Request $r): Response
    {
        $this->admin();$q=mb_substr(trim((string)$r->query->get('q','')),0,100);$rows=$this->db->fetchAllAssociative("SELECT a.*,u.email,u.display_name FROM audit_event a LEFT JOIN app_user u ON u.id=a.user_id WHERE a.event LIKE ? OR COALESCE(a.details,'') LIKE ? OR COALESCE(u.email,'') LIKE ? ORDER BY a.id DESC LIMIT 500",['%'.$q.'%','%'.$q.'%','%'.$q.'%']);
        return $this->render('admin/audit.html.twig',['categories'=>$this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=0 ORDER BY position,id'),'rows'=>$rows,'q'=>$q]);
    }

    #[Route('/users',name:'admin_users',methods:['GET','POST'])]
    public function users(Request $r,UserPasswordHasherInterface $hasher): Response
    {
        $admin=$this->admin();
        if ($r->isMethod('POST') && $this->isCsrfTokenValid('create-user',(string)$r->request->get('_token'))) {
            $email=mb_strtolower(trim((string)$r->request->get('email'))); $name=trim((string)$r->request->get('name')); $pass=(string)$r->request->get('password');
            if (filter_var($email,FILTER_VALIDATE_EMAIL) && mb_strlen($name)>1 && strlen($pass)>=14 && !(bool)$this->db->fetchOne('SELECT 1 FROM app_user WHERE email=?',[$email])) {
                $draft=new User(0,$email,$name,'',[],true,false); $this->db->insert('app_user',['email'=>$email,'display_name'=>$name,'password'=>$hasher->hashPassword($draft,$pass),'roles'=>'[]','active'=>1,'is_admin'=>0,'created_at'=>date('Y-m-d H:i:s')]);
                $id=(int)$this->db->lastInsertId();
                foreach (($r->request->all()['grant'] ?? []) as $cat=>$permissions) { $permissions=array_values(array_intersect((array)$permissions,['read','create','edit','delete','download','manage'])); if ($permissions) $this->db->insert('category_grant',['user_id'=>$id,'category_id'=>(int)$cat,'permissions'=>json_encode($permissions,JSON_THROW_ON_ERROR)]); }
                $this->audit->log('user.created',$admin,['user_id'=>$id]); $this->addFlash('success','Utilisateur créé.'); return $this->redirectToRoute('admin_users');
            }
            $this->addFlash('error','Adresse, nom, unicité et mot de passe de 14 caractères minimum requis.');
        }
        if ($r->isMethod('POST') && $r->request->get('action')==='toggle') {
            $id=(int)$r->request->get('user_id'); if ($id!==$admin->id && $this->isCsrfTokenValid('toggle-user-'.$id,(string)$r->request->get('_token'))) { $this->db->executeStatement('UPDATE app_user SET active=1-active,session_version=session_version+1 WHERE id=? AND is_admin=0',[$id]); $this->audit->log('user.status_changed',$admin,['user_id'=>$id]); return $this->redirectToRoute('admin_users'); }
        }
        if ($r->isMethod('POST') && $r->request->get('action')==='grant') {
            $id=(int)$r->request->get('user_id'); if ($this->isCsrfTokenValid('grant-user-'.$id,(string)$r->request->get('_token'))) {
                $this->db->delete('category_grant',['user_id'=>$id]); foreach (($r->request->all()['grant'] ?? []) as $cat=>$permissions) { $permissions=array_values(array_intersect((array)$permissions,['read','create','edit','delete','download','manage'])); if ($permissions) $this->db->insert('category_grant',['user_id'=>$id,'category_id'=>(int)$cat,'permissions'=>json_encode($permissions,JSON_THROW_ON_ERROR)]); }
                $this->audit->log('user.permissions_changed',$admin,['user_id'=>$id]); return $this->redirectToRoute('admin_users');
            }
        }
        $users=$this->db->fetchAllAssociative('SELECT id,email,display_name,active,is_admin FROM app_user ORDER BY is_admin DESC,display_name'); $cats=$this->db->fetchAllAssociative('SELECT id,name FROM category ORDER BY position,id');
        foreach ($users as &$user) { $raw=$this->db->fetchAllKeyValue('SELECT category_id,permissions FROM category_grant WHERE user_id=?',[$user['id']]); $user['grants']=[]; foreach($raw as $cat=>$permissions) $user['grants'][$cat]=json_decode((string)$permissions,true) ?: []; } unset($user);
        return $this->render('admin/users.html.twig',['categories'=>$cats,'users'=>$users,'sidebarCategories'=>$cats]);
    }
}

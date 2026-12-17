<?php
declare(strict_types=1);
namespace App\Controller;

use App\Security\User;
use App\Service\Access;
use App\Service\AuditLogger;
use App\Service\Money;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[Route]
final class AppController extends AbstractController
{
    public function __construct(private Connection $db, private Access $access, private AuditLogger $audit) {}
    private function u(): User { $u=$this->getUser(); if (!$u instanceof User) throw $this->createAccessDeniedException(); return $u; }
    private function check(Request $r,string $id): bool { return $this->isCsrfTokenValid($id,(string)$r->request->get('_token')); }
    private function externalUrl(mixed $value): ?string
    {
        $url=trim((string)$value);if($url==='')return null;if(strlen($url)>2048||!filter_var($url,FILTER_VALIDATE_URL))return null;$parts=parse_url($url);if(!is_array($parts)||!isset($parts['host'],$parts['scheme'])||!in_array(strtolower($parts['scheme']),['http','https'],true))return null;return $url;
    }
    private function categories(User $u): array
    {
        if ($u->admin) return $this->db->fetchAllAssociative('SELECT * FROM category WHERE is_archived=0 ORDER BY position,id');
        return $this->db->fetchAllAssociative("SELECT c.* FROM category c JOIN category_grant g ON g.category_id=c.id WHERE g.user_id=? AND JSON_CONTAINS(g.permissions, JSON_QUOTE('read')) ORDER BY c.position,c.id",[$u->id]);
    }

    #[Route('/setup', name:'app_setup', methods:['GET','POST'])]
    public function setup(Request $r, UserPasswordHasherInterface $hasher): Response
    {
        if ((int)$this->db->fetchOne('SELECT COUNT(*) FROM app_user') > 0) return $this->redirectToRoute('app_login');
        if ($r->isMethod('POST') && $this->check($r,'setup')) {
            $email=mb_strtolower(trim((string)$r->request->get('email'))); $name=trim((string)$r->request->get('name')); $pass=(string)$r->request->get('password');
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($pass)<14 || $pass!==$r->request->get('confirm') || strlen($name)<2) { $this->addFlash('error','Vérifiez les champs. Le mot de passe doit contenir au moins 14 caractères.'); }
            else {
                $lock=(int)$this->db->fetchOne("SELECT GET_LOCK('myvault_first_admin', 5)");
                if($lock!==1){$this->addFlash('error','Installation déjà en cours. Réessayez.');}
                else try {
                    $created=$this->db->transactional(function() use ($email,$name,$pass,$hasher): bool {
                        if((int)$this->db->fetchOne('SELECT COUNT(*) FROM app_user')>0)return false;
                        $draft=new User(0,$email,$name,'',[],true,true); $hash=$hasher->hashPassword($draft,$pass);
                        $this->db->insert('app_user',['email'=>$email,'display_name'=>$name,'password'=>$hash,'roles'=>'[]','active'=>1,'is_admin'=>1,'created_at'=>date('Y-m-d H:i:s')]);
                        foreach ([['Bien personnel','house','#6e91c7'],['Documents','file-text','#a18bcc']] as [$title,$icon,$color]) $this->db->insert('category',['name'=>$title,'icon'=>$icon,'color'=>$color,'is_system'=>1,'is_archived'=>0,'position'=>0,'created_at'=>date('Y-m-d H:i:s')]); return true;
                    });
                    if(!$created)return $this->redirectToRoute('app_login');
                    $this->audit->log('setup.admin_created'); $this->addFlash('success','Compte administrateur créé. Vous pouvez vous connecter.'); return $this->redirectToRoute('app_login');
                } finally { $this->db->fetchOne("SELECT RELEASE_LOCK('myvault_first_admin')"); }
            }
        }
        return $this->render('security/setup.html.twig');
    }

    #[Route('/login', name:'app_login', methods:['GET','POST'])]
    public function login(AuthenticationUtils $auth): Response { if ($this->getUser()) return $this->redirectToRoute('app_dashboard'); return $this->render('security/login.html.twig',['last_username'=>$auth->getLastUsername(),'error'=>$auth->getLastAuthenticationError()]); }
    #[Route('/logout', name:'app_logout', methods:['POST'])]
    public function logout(): never { throw new \LogicException('Intercepted by the firewall.'); }

    #[Route('/', name:'app_dashboard', methods:['GET'])]
    public function dashboard(): Response
    {
        $u=$this->u(); $categories=$this->categories($u); $ids=array_column($categories,'id');
        $filter=$ids ? ' WHERE l.category_id IN ('.implode(',',array_map('intval',$ids)).')' : ' WHERE 1=0';
        $metrics=$this->db->fetchAssociative("SELECT COUNT(i.id) item_count, COALESCE(SUM(i.quantity),0) quantity, COALESCE(SUM(CASE WHEN i.current_value IS NOT NULL THEN i.current_value*i.quantity ELSE 0 END),0) asset_value FROM vault_item i JOIN vault_list l ON l.id=i.list_id $filter AND COALESCE(i.status,'') NOT IN ('Vendu','Archivé')") ?: [];
        $sum = $ids ? $this->db->fetchAssociative('SELECT COALESCE(SUM(CASE WHEN type=\'income\' THEN amount ELSE 0 END),0) income, COALESCE(SUM(CASE WHEN type=\'expense\' THEN amount ELSE 0 END),0) expenses FROM financial_operation WHERE category_id IN ('.implode(',',array_map('intval',$ids)).')') : ['income'=>0,'expenses'=>0];
        $recent=$ids ? $this->db->fetchAllAssociative('SELECT f.*,c.name category_name FROM financial_operation f LEFT JOIN category c ON c.id=f.category_id WHERE f.category_id IN ('.implode(',',array_map('intval',$ids)).') ORDER BY f.occurred_at DESC,f.id DESC LIMIT 8') : [];
        $downloadIds=array_map(static fn(array $c):int=>(int)$c['id'],array_values(array_filter($categories,fn(array $c):bool=>$this->access->can($u,(int)$c['id'],'download'))));$files=$downloadIds ? $this->db->fetchAllAssociative('SELECT * FROM stored_file WHERE category_id IN ('.implode(',',array_map('intval',$downloadIds)).') AND kind=\'document\' ORDER BY id DESC LIMIT 5') : [];
        return $this->render('app/dashboard.html.twig',['categories'=>$categories,'metrics'=>$metrics,'income'=>$sum['income'],'expenses'=>$sum['expenses'],'recent'=>$recent,'files'=>$files,'projects'=>count(array_filter($categories,static fn(array $c):bool=>!(bool)$c['is_system'])),'balance'=>Money::formatSigned((Money::parse($sum['income'])??0)-(Money::parse($sum['expenses'])??0))]);
    }

    #[Route('/categories', name:'category_create', methods:['POST'])]
    public function createCategory(Request $r): Response
    {
        $u=$this->u(); if (!$u->admin) throw $this->createAccessDeniedException();
        if (!$this->check($r,'category')) return $this->redirectToRoute('app_dashboard');
        $name=trim((string)$r->request->get('name')); if ($name!=='' && mb_strlen($name)<=120) $this->db->insert('category',['name'=>$name,'icon'=>'folder','color'=>'#8792a2','is_system'=>0,'is_archived'=>0,'position'=>(int)$this->db->fetchOne('SELECT COALESCE(MAX(position),-1)+1 FROM category'),'created_at'=>date('Y-m-d H:i:s')]);
        $this->audit->log('category.created',$u,['name'=>$name]); return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/category/{id}', name:'category_show', methods:['GET'])]
    public function category(int $id,Request $r): Response
    {
        $u=$this->u(); $this->access->require($u,$id,'read');
        $category=$this->db->fetchAssociative('SELECT * FROM category WHERE id=?',[$id]); if (!$category) throw $this->createNotFoundException();
        $lists=$this->db->fetchAllAssociative('SELECT * FROM vault_list WHERE category_id=? ORDER BY position,id',[$id]);
        $listIds=array_map('intval',array_column($lists,'id'));$itemsByList=[];$pageParams=$r->query->all()['page']??[];if(!is_array($pageParams))$pageParams=[];$counts=$listIds?$this->db->fetchAllKeyValue('SELECT list_id,COUNT(*) FROM vault_item WHERE list_id IN ('.implode(',',$listIds).') GROUP BY list_id'):[];
        foreach($lists as &$list){$listId=(int)$list['id'];$total=(int)($counts[$listId]??0);$pageCount=max(1,(int)ceil($total/30));$page=max(1,min($pageCount,(int)($pageParams[$listId]??1)));$list['item_count']=$total;$list['page']=$page;$list['page_count']=$pageCount;$offset=($page-1)*30;$itemsByList[$listId]=$total?$this->db->fetchAllAssociative('SELECT * FROM vault_item WHERE list_id=? ORDER BY id DESC LIMIT 30 OFFSET '.$offset,[$listId]):[];$list['items']=$itemsByList[$listId];}unset($list);
        $itemIds=[]; foreach($lists as $list) foreach($list['items'] as $item) $itemIds[]=(int)$item['id']; $imageMap=[]; if($itemIds){$images=$this->db->fetchAllAssociative('SELECT * FROM stored_file WHERE item_id IN ('.implode(',',array_map('intval',$itemIds)).') AND kind=\'image\' ORDER BY id'); foreach($images as $image)$imageMap[$image['item_id']][]=$image;} foreach($lists as &$list) foreach($list['items'] as &$item)$item['images']=$imageMap[$item['id']]??[]; unset($list,$item);
        $docs=$this->db->fetchAllAssociative("SELECT * FROM stored_file WHERE category_id=? AND kind='document' ORDER BY COALESCE(folder_name,''),id DESC",[$id]);$docsByFolder=[];foreach($docs as $doc)$docsByFolder[$doc['folder_name']?:'Sans dossier'][]=$doc;
        $canEdit=$this->access->can($u,$id,'edit');$attachableItems=$canEdit?$this->db->fetchAllAssociative("SELECT i.id,i.title FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE l.category_id=? AND COALESCE(i.status,'') NOT IN ('Archivé','Vendu') ORDER BY i.title",[$id]):[];
        $movable=$u->admin?$this->db->fetchAllAssociative('SELECT l.id,l.title,c.name category_name FROM vault_list l JOIN category c ON c.id=l.category_id WHERE c.is_archived=0 ORDER BY c.position,c.id,l.position,l.id'):$this->db->fetchAllAssociative("SELECT l.id,l.title,c.name category_name FROM vault_list l JOIN category c ON c.id=l.category_id JOIN category_grant g ON g.category_id=c.id WHERE g.user_id=? AND JSON_CONTAINS(g.permissions,JSON_QUOTE('edit')) AND c.is_archived=0 ORDER BY c.position,c.id,l.position,l.id",[$u->id]);
        return $this->render('category/show.html.twig',['categories'=>$this->categories($u),'category'=>$category,'lists'=>$lists,'docs'=>$docs,'docsByFolder'=>$docsByFolder,'attachableItems'=>$attachableItems,'movableLists'=>$movable,'canCreate'=>$this->access->can($u,$id,'create'),'canEdit'=>$canEdit,'canDelete'=>$this->access->can($u,$id,'delete'),'canDownload'=>$this->access->can($u,$id,'download'),'canManage'=>$this->access->can($u,$id,'manage')]);
    }

    #[Route('/category/{id}/edit', name:'category_edit', methods:['POST'])]
    public function editCategory(int $id, Request $r): Response
    {
        $u=$this->u(); if (!$u->admin) throw $this->createAccessDeniedException(); if (!$this->check($r,'edit-category-'.$id)) throw $this->createAccessDeniedException();
        $c=$this->db->fetchAssociative('SELECT * FROM category WHERE id=?',[$id]); if (!$c || $c['is_system']) throw $this->createAccessDeniedException('Catégorie permanente.');
        $action=(string)$r->request->get('action');
        if ($action==='archive') $this->db->update('category',['is_archived'=>1],['id'=>$id]);
        elseif ($action==='delete') {
            $hasHistory=(int)$this->db->fetchOne('SELECT (SELECT COUNT(*) FROM vault_list WHERE category_id=?) + (SELECT COUNT(*) FROM stored_file WHERE category_id=?) + (SELECT COUNT(*) FROM financial_operation WHERE category_id=?)',[$id,$id,$id]);
            if ($hasHistory>0) $this->addFlash('error','Cette catégorie contient encore des données. Archivez-la pour préserver l’historique.');
            else $this->db->delete('category',['id'=>$id]);
        } else { $name=trim((string)$r->request->get('name'));$icon=trim((string)$r->request->get('icon','folder'));$color=(string)$r->request->get('color','#8792a2');if($name!==''&&mb_strlen($name)<=120&&mb_strlen($icon)<=32&&preg_match('/^#[0-9a-fA-F]{6}$/D',$color))$this->db->update('category',['name'=>$name,'icon'=>$icon,'color'=>$color],['id'=>$id]); }
        $this->audit->log('category.changed',$u,['category_id'=>$id,'action'=>$action]); return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/category/{id}/reorder',name:'category_reorder',methods:['POST'])]
    public function reorderCategory(int $id,Request $r):Response
    {
        $u=$this->u();if(!$u->admin)throw $this->createAccessDeniedException();if(!$this->check($r,'reorder-category-'.$id))throw $this->createAccessDeniedException();$category=$this->db->fetchAssociative('SELECT * FROM category WHERE id=? AND is_system=0',[$id]);if(!$category)throw $this->createNotFoundException();$ids=array_map('intval',array_column($this->db->fetchAllAssociative('SELECT id FROM category WHERE is_system=0 AND is_archived=0 ORDER BY position,id'),'id'));$index=array_search($id,$ids,true);$target=$index+((string)$r->request->get('direction')==='up'?-1:1);if($index!==false&&isset($ids[$target])){[$ids[$index],$ids[$target]]=[$ids[$target],$ids[$index]];foreach($ids as $position=>$categoryId)$this->db->update('category',['position'=>$position],['id'=>$categoryId]);}return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/category/{id}/lists', name:'list_create', methods:['POST'])]
    public function createList(int $id, Request $r): Response
    {
        $u=$this->u(); $this->access->require($u,$id,'create'); if (!$this->check($r,'list-'.$id)) throw $this->createAccessDeniedException();
        $title=trim((string)$r->request->get('title')); if ($title!=='') $this->db->insert('vault_list',['category_id'=>$id,'title'=>$title,'description'=>trim((string)$r->request->get('description')) ?: null,'position'=>(int)$this->db->fetchOne('SELECT COALESCE(MAX(position),-1)+1 FROM vault_list WHERE category_id=?',[$id]),'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')]);
        return $this->redirectToRoute('category_show',['id'=>$id]);
    }

    #[Route('/list/{id}/reorder',name:'list_reorder',methods:['POST'])]
    public function reorderList(int $id,Request $r):Response
    {
        $u=$this->u();$list=$this->db->fetchAssociative('SELECT * FROM vault_list WHERE id=?',[$id]);if(!$list)throw $this->createNotFoundException();$this->access->require($u,(int)$list['category_id'],'edit');if(!$this->check($r,'reorder-list-'.$id))throw $this->createAccessDeniedException();$ids=array_map('intval',array_column($this->db->fetchAllAssociative('SELECT id FROM vault_list WHERE category_id=? ORDER BY position,id',[$list['category_id']]),'id'));$index=array_search($id,$ids,true);$target=$index+((string)$r->request->get('direction')==='up'?-1:1);if($index!==false&&isset($ids[$target])){[$ids[$index],$ids[$target]]=[$ids[$target],$ids[$index]];foreach($ids as $position=>$listId)$this->db->update('vault_list',['position'=>$position,'updated_at'=>date('Y-m-d H:i:s')],['id'=>$listId]);}return $this->redirectToRoute('category_show',['id'=>$list['category_id']]);
    }

    #[Route('/list/{id}/edit', name:'list_edit', methods:['POST'])]
    public function editList(int $id, Request $r): Response
    {
        $u=$this->u(); $list=$this->db->fetchAssociative('SELECT * FROM vault_list WHERE id=?',[$id]); if(!$list)throw $this->createNotFoundException(); $this->access->require($u,(int)$list['category_id'],'edit'); if(!$this->check($r,'edit-list-'.$id))throw $this->createAccessDeniedException();
        $title=trim((string)$r->request->get('title')); if($title!=='')$this->db->update('vault_list',['title'=>$title,'description'=>trim((string)$r->request->get('description'))?:null,'updated_at'=>date('Y-m-d H:i:s')],['id'=>$id]); return $this->redirectToRoute('category_show',['id'=>$list['category_id']]);
    }

    #[Route('/list/{id}/delete', name:'list_delete', methods:['POST'])]
    public function deleteList(int $id, Request $r): Response
    {
        $u=$this->u(); $list=$this->db->fetchAssociative('SELECT * FROM vault_list WHERE id=?',[$id]); if(!$list)throw $this->createNotFoundException(); $this->access->require($u,(int)$list['category_id'],'delete'); if(!$this->check($r,'delete-list-'.$id))throw $this->createAccessDeniedException();
        $hasHistory=(int)$this->db->fetchOne('SELECT (SELECT COUNT(*) FROM vault_item WHERE list_id=?) + (SELECT COUNT(*) FROM financial_operation f JOIN vault_item i ON i.id=f.item_id WHERE i.list_id=?)',[$id,$id]);
        if($hasHistory>0)$this->addFlash('error','Cette liste contient des éléments ou opérations. Archivez les éléments pour conserver leur historique.');
        else{$this->db->delete('vault_list',['id'=>$id]);$this->audit->log('list.deleted',$u,['category_id'=>$list['category_id'],'list_id'=>$id]);}
        return $this->redirectToRoute('category_show',['id'=>$list['category_id']]);
    }

    #[Route('/category/{id}/operation', name:'operation_create', methods:['POST'])]
    public function createOperation(int $id,Request $r):Response
    {
        $u=$this->u();$this->access->require($u,$id,'create');if(!$this->check($r,'operation-'.$id))throw $this->createAccessDeniedException();
        $label=trim((string)$r->request->get('label'));$type=(string)$r->request->get('type');$amount=Money::parse($r->request->get('amount'));$date=(string)$r->request->get('date',date('Y-m-d'));$dateObject=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if($label===''||mb_strlen($label)>180||!in_array($type,['income','expense'],true)||$amount===null||$amount===0||$dateObject===false||$dateObject->format('Y-m-d')!==$date){$this->addFlash('error','Vérifiez le libellé, le montant et la date de l’opération.');return $this->redirectToRoute('category_show',['id'=>$id]);}
        $this->db->insert('financial_operation',['item_id'=>null,'category_id'=>$id,'user_id'=>$u->id,'type'=>$type,'amount'=>Money::format($amount),'label'=>$label,'occurred_at'=>$date,'created_at'=>date('Y-m-d H:i:s')]);
        $this->audit->log('finance.operation_created',$u,['category_id'=>$id,'type'=>$type,'amount'=>Money::format($amount)]);$this->addFlash('success','Opération ajoutée à l’historique.');return $this->redirectToRoute('category_show',['id'=>$id]);
    }

    #[Route('/list/{id}/item', name:'item_create', methods:['POST'])]
    public function createItem(int $id, Request $r): Response
    {
        $u=$this->u(); $list=$this->db->fetchAssociative('SELECT * FROM vault_list WHERE id=?',[$id]); if (!$list) throw $this->createNotFoundException(); $this->access->require($u,(int)$list['category_id'],'create');
        if (!$this->check($r,'item-'.$id)) throw $this->createAccessDeniedException();
        $title=trim((string)$r->request->get('title')); $amount=Money::parse($r->request->get('amount')); $value=Money::parse($r->request->get('value')); $qty=(int)$r->request->get('quantity',1); $type=(string)$r->request->get('type','neutral');$date=(string)$r->request->get('date',date('Y-m-d'));$dateObject=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);$status=(string)$r->request->get('status','En possession');$url=$this->externalUrl($r->request->get('url'));
        if ($title==='' || mb_strlen($title)>180 || !in_array($type,['income','expense','neutral'],true) || ($r->request->get('amount')!=='' && $amount===null) || ($r->request->get('value')!=='' && $value===null) || $qty<1 || $qty>100000 || ($amount!==null && $amount*$qty>999999999999) || ($value!==null && $value*$qty>999999999999) || !$dateObject || $dateObject->format('Y-m-d')!==$date || !in_array($status,['En possession','En stock','En cours d’utilisation','À vendre','Vendu','Archivé','En attente'],true) || ($r->request->get('url')!==null && trim((string)$r->request->get('url'))!=='' && $url===null)) { $this->addFlash('error','Vérifiez les informations de l’élément.'); return $this->redirectToRoute('category_show',['id'=>$list['category_id']]); }
        $this->db->transactional(function() use ($u,$list,$r,$title,$amount,$value,$qty,$type,$date,$status,$url) {
            $this->db->insert('vault_item',['list_id'=>$list['id'],'created_by'=>$u->id,'title'=>$title,'description'=>trim((string)$r->request->get('description')) ?: null,'purchase_price'=>$amount!==null?Money::format($amount):null,'current_value'=>$value!==null?Money::format($value):null,'financial_type'=>$type,'operation_date'=>$date,'quantity'=>$qty,'external_url'=>$url,'status'=>$status,'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')]);
            $item=(int)$this->db->lastInsertId();
            $this->db->insert('stock_movement',['item_id'=>$item,'user_id'=>$u->id,'movement_type'=>'opening','quantity_delta'=>in_array($status,['Vendu','Archivé'],true)?0:$qty,'quantity_after'=>in_array($status,['Vendu','Archivé'],true)?0:$qty,'status_after'=>$status,'occurred_at'=>$date,'created_at'=>date('Y-m-d H:i:s')]);
            if ($amount!==null && $type!=='neutral') $this->db->insert('financial_operation',['item_id'=>$item,'category_id'=>$list['category_id'],'user_id'=>$u->id,'type'=>$type,'amount'=>Money::format($amount*$qty),'label'=>$title,'occurred_at'=>$date,'created_at'=>date('Y-m-d H:i:s')]);
            if ($value!==null) $this->db->insert('valuation',['item_id'=>$item,'user_id'=>$u->id,'value'=>Money::format($value*$qty),'valued_at'=>$date,'created_at'=>date('Y-m-d H:i:s')]);
        });
        $this->audit->log('item.created',$u,['category_id'=>$list['category_id'],'title'=>$title]); return $this->redirectToRoute('category_show',['id'=>$list['category_id']]);
    }

    #[Route('/item/{id}/edit', name:'item_edit', methods:['POST'])]
    public function editItem(int $id, Request $r): Response
    {
        $u=$this->u(); $row=$this->db->fetchAssociative('SELECT i.*,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$id]); if (!$row) throw $this->createNotFoundException(); $this->access->require($u,(int)$row['category_id'],'edit');
        if (!$this->check($r,'edit-item-'.$id)) throw $this->createAccessDeniedException();
        $title=trim((string)$r->request->get('title')); if ($title==='') throw $this->createNotFoundException();
        $value=Money::parse($r->request->get('value'));$price=Money::parse($r->request->get('amount'));$newType=(string)$r->request->get('type',$row['financial_type']);if(($r->request->get('value')!==''&&$value===null)||($r->request->get('amount')!==''&&$price===null)||!in_array($newType,['income','expense','neutral'],true))throw $this->createNotFoundException();
        $qty=(int)$r->request->get('quantity',1);if($qty<1||$qty>100000||($value??0)*$qty>999999999999||($price??0)*$qty>999999999999)throw $this->createNotFoundException();$date=(string)$r->request->get('date',$row['operation_date']?:date('Y-m-d'));$dateObject=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);$status=(string)$r->request->get('status',$row['status']?:'En possession');$rawUrl=$r->request->get('url',$row['external_url']);$url=$this->externalUrl($rawUrl);if(!$dateObject||$dateObject->format('Y-m-d')!==$date||!in_array($status,['En possession','En stock','En cours d’utilisation','À vendre','Vendu','Archivé','En attente'],true)||($rawUrl!==null&&trim((string)$rawUrl)!==''&&$url===null))throw $this->createNotFoundException();
        $oldPrice=Money::parse($row['purchase_price'])??0;$newPrice=$price??0;$oldTotal=$oldPrice*(int)$row['quantity'];$newTotal=$newPrice*$qty;$oldType=(string)$row['financial_type'];$now=date('Y-m-d H:i:s');
        $this->db->transactional(function()use($u,$row,$id,$title,$r,$value,$price,$qty,$newType,$date,$status,$url,$oldPrice,$newPrice,$oldTotal,$newTotal,$oldType,$now):void{
            $this->db->update('vault_item',['title'=>$title,'description'=>trim((string)$r->request->get('description'))?:null,'purchase_price'=>$price!==null?Money::format($price):null,'current_value'=>$value!==null?Money::format($value):null,'financial_type'=>$newType,'operation_date'=>$date,'quantity'=>$qty,'external_url'=>$url,'status'=>$status,'updated_at'=>$now],['id'=>$id]);
            $adjustmentDate=date('Y-m-d');$addOperation=function(string $type,int $cents,string $suffix)use($u,$row,$id,$title,$adjustmentDate,$now):void{if($cents>0)$this->db->insert('financial_operation',['item_id'=>$id,'category_id'=>$row['category_id'],'user_id'=>$u->id,'type'=>$type,'amount'=>Money::format($cents),'label'=>mb_substr($title.$suffix,0,180),'occurred_at'=>$adjustmentDate,'created_at'=>$now]);};
            if($oldType===$newType){$delta=$newTotal-$oldTotal;if($delta!==0&&$newType!=='neutral')$addOperation($delta>0?$newType:($newType==='expense'?'income':'expense'),abs($delta),' — ajustement');}
            else{if($oldType!=='neutral')$addOperation($oldType==='expense'?'income':'expense',$oldTotal,' — contrepassation');if($newType!=='neutral')$addOperation($newType,$newTotal,' — ajustement');}
            if($value!==null)$this->db->insert('valuation',['item_id'=>$id,'user_id'=>$u->id,'value'=>Money::format($value*$qty),'valued_at'=>$adjustmentDate,'created_at'=>$now]);
            $oldActive=in_array($row['status'],['Vendu','Archivé'],true)?0:(int)$row['quantity'];$newActive=in_array($status,['Vendu','Archivé'],true)?0:$qty;$stockDelta=$newActive-$oldActive;if($stockDelta!==0||(int)$row['quantity']!==$qty||$row['status']!==$status)$this->db->insert('stock_movement',['item_id'=>$id,'user_id'=>$u->id,'movement_type'=>$stockDelta>0?'entry':($stockDelta<0?'exit':'status'),'quantity_delta'=>$stockDelta,'quantity_after'=>$newActive,'status_before'=>$row['status'],'status_after'=>$status,'occurred_at'=>$adjustmentDate,'created_at'=>$now]);
        });
        $this->audit->log('item.updated',$u,['item_id'=>$id,'financial_change'=>($oldPrice!==$newPrice||$oldType!==$newType)]); return $this->redirectToRoute('category_show',['id'=>$row['category_id']]);
    }

    #[Route('/item/{id}/move', name:'item_move', methods:['POST'])]
    public function moveItem(int $id,Request $r): Response
    {
        $u=$this->u();$item=$this->db->fetchAssociative('SELECT i.*,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$id]);if(!$item)throw $this->createNotFoundException();$this->access->require($u,(int)$item['category_id'],'edit');if(!$this->check($r,'move-item-'.$id))throw $this->createAccessDeniedException();$target=(int)$r->request->get('list_id');$list=$this->db->fetchAssociative('SELECT * FROM vault_list WHERE id=?',[$target]);if(!$list)throw $this->createNotFoundException();$this->access->require($u,(int)$list['category_id'],'edit');$this->db->update('vault_item',['list_id'=>$target,'updated_at'=>date('Y-m-d H:i:s')],['id'=>$id]);$this->audit->log('item.moved',$u,['item_id'=>$id,'from_category'=>$item['category_id'],'to_category'=>$list['category_id']]);return $this->redirectToRoute('category_show',['id'=>$list['category_id']]);
    }

    #[Route('/item/{id}/duplicate', name:'item_duplicate', methods:['POST'])]
    public function duplicateItem(int $id, Request $r): Response
    {
        $u=$this->u(); $item=$this->db->fetchAssociative('SELECT i.*,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$id]); if(!$item)throw $this->createNotFoundException(); $this->access->require($u,(int)$item['category_id'],'create'); if(!$this->check($r,'duplicate-item-'.$id))throw $this->createAccessDeniedException();
        $newId=$this->db->transactional(function()use($item,$u):int{$now=date('Y-m-d H:i:s');$active=in_array($item['status'],['Vendu','Archivé'],true)?0:(int)$item['quantity'];$this->db->insert('vault_item',['list_id'=>$item['list_id'],'created_by'=>$u->id,'title'=>$item['title'].' (copie)','description'=>$item['description'],'purchase_price'=>$item['purchase_price'],'current_value'=>$item['current_value'],'financial_type'=>$item['financial_type'],'operation_date'=>$item['operation_date'],'quantity'=>$item['quantity'],'external_url'=>$item['external_url'],'status'=>$item['status'],'created_at'=>$now,'updated_at'=>$now]);$newId=(int)$this->db->lastInsertId();$this->db->insert('stock_movement',['item_id'=>$newId,'user_id'=>$u->id,'movement_type'=>'opening','quantity_delta'=>$active,'quantity_after'=>$active,'status_after'=>$item['status'],'occurred_at'=>$item['operation_date']?:date('Y-m-d'),'created_at'=>$now]);if($item['current_value']!==null)$this->db->insert('valuation',['item_id'=>$newId,'user_id'=>$u->id,'value'=>Money::format((Money::parse($item['current_value'])??0)*(int)$item['quantity']),'valued_at'=>$item['operation_date']?:date('Y-m-d'),'created_at'=>$now]);return $newId;});
        $this->audit->log('item.duplicated',$u,['source_id'=>$id,'item_id'=>$newId]); return $this->redirectToRoute('category_show',['id'=>$item['category_id']]);
    }

    #[Route('/item/{id}/delete', name:'item_delete', methods:['POST'])]
    public function deleteItem(int $id, Request $r): Response
    {
        $u=$this->u(); $row=$this->db->fetchAssociative('SELECT i.*,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$id]); if (!$row) throw $this->createNotFoundException(); $this->access->require($u,(int)$row['category_id'],'delete'); if (!$this->check($r,'delete-item-'.$id)) throw $this->createAccessDeniedException();
        $now=date('Y-m-d H:i:s');$this->db->transactional(function()use($u,$row,$id,$now):void{$wasActive=!in_array($row['status'],['Vendu','Archivé'],true);$this->db->update('vault_item',['status'=>'Archivé','updated_at'=>$now],['id'=>$id]);$this->db->insert('stock_movement',['item_id'=>$id,'user_id'=>$u->id,'movement_type'=>'exit','quantity_delta'=>$wasActive?-(int)$row['quantity']:0,'quantity_after'=>0,'status_before'=>$row['status'],'status_after'=>'Archivé','occurred_at'=>date('Y-m-d'),'created_at'=>$now]);});$this->audit->log('item.archived',$u,['item_id'=>$id]); return $this->redirectToRoute('category_show',['id'=>$row['category_id']]);
    }

    #[Route('/item/{id}',name:'item_show',methods:['GET'])]
    public function showItem(int $id):Response
    {
        $u=$this->u();$item=$this->db->fetchAssociative('SELECT i.*,l.title list_title,l.category_id,c.name category_name,c.color category_color FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE i.id=?',[$id]);if(!$item)throw $this->createNotFoundException();$this->access->require($u,(int)$item['category_id'],'read');
        $files=$this->db->fetchAllAssociative('SELECT * FROM stored_file WHERE item_id=? ORDER BY kind,id',[$id]);$valuations=$this->db->fetchAllAssociative('SELECT v.*,u.display_name FROM valuation v LEFT JOIN app_user u ON u.id=v.user_id WHERE v.item_id=? ORDER BY v.valued_at DESC,v.id DESC LIMIT 100',[$id]);$operations=$this->db->fetchAllAssociative('SELECT f.*,u.display_name FROM financial_operation f LEFT JOIN app_user u ON u.id=f.user_id WHERE f.item_id=? ORDER BY f.occurred_at DESC,f.id DESC LIMIT 100',[$id]);$stockHistory=$this->db->fetchAllAssociative('SELECT s.*,u.display_name FROM stock_movement s LEFT JOIN app_user u ON u.id=s.user_id WHERE s.item_id=? ORDER BY s.occurred_at DESC,s.id DESC LIMIT 100',[$id]);
        return $this->render('app/item.html.twig',['categories'=>$this->categories($u),'item'=>$item,'files'=>$files,'valuations'=>$valuations,'operations'=>$operations,'stockHistory'=>$stockHistory,'canCreate'=>$this->access->can($u,(int)$item['category_id'],'create'),'canEdit'=>$this->access->can($u,(int)$item['category_id'],'edit'),'canDelete'=>$this->access->can($u,(int)$item['category_id'],'delete'),'canDownload'=>$this->access->can($u,(int)$item['category_id'],'download')]);
    }

    #[Route('/item/{id}/operation',name:'item_operation_create',methods:['POST'])]
    public function createItemOperation(int $id,Request $r):Response
    {
        $u=$this->u();$item=$this->db->fetchAssociative('SELECT i.id,i.title,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$id]);if(!$item)throw $this->createNotFoundException();$categoryId=(int)$item['category_id'];$this->access->require($u,$categoryId,'create');if(!$this->check($r,'item-operation-'.$id))throw $this->createAccessDeniedException();
        $label=trim((string)$r->request->get('label'));$type=(string)$r->request->get('type');$amount=Money::parse($r->request->get('amount'));$date=(string)$r->request->get('date',date('Y-m-d'));$dateObject=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if($label===''||mb_strlen($label)>180||!in_array($type,['income','expense'],true)||$amount===null||$amount===0||$dateObject===false||$dateObject->format('Y-m-d')!==$date){$this->addFlash('error','Vérifiez le libellé, le montant et la date de l’opération.');return $this->redirectToRoute('item_show',['id'=>$id]);}
        $this->db->insert('financial_operation',['item_id'=>$id,'category_id'=>$categoryId,'user_id'=>$u->id,'type'=>$type,'amount'=>Money::format($amount),'label'=>$label,'occurred_at'=>$date,'created_at'=>date('Y-m-d H:i:s')]);$this->audit->log('finance.item_operation_created',$u,['item_id'=>$id,'category_id'=>$categoryId,'type'=>$type,'amount'=>Money::format($amount)]);$this->addFlash('success','Opération liée à cet élément.');return $this->redirectToRoute('item_show',['id'=>$id]);
    }

    #[Route('/stats', name:'app_stats', methods:['GET'])]
    public function stats(Request $r): Response
    {
        $u=$this->u();
        $categories=$this->categories($u);
        $allIds=array_map('intval',array_column($categories,'id'));
        $categoryId=(int)$r->query->get('category',0);
        $ids=$categoryId&&in_array($categoryId,$allIds,true)?[$categoryId]:$allIds;
        $in=$ids?implode(',',array_map('intval',$ids)):'0';
        $period=(string)$r->query->get('period','30d');
        if(!in_array($period,['7d','30d','90d','ytd','all','custom'],true))$period='30d';
        $from=null;$to=null;$dateSql='';$dateParams=[];$openingSql=null;
        if($period==='custom'){
            $from=(string)$r->query->get('from','');$to=(string)$r->query->get('to','');
            $valid=static fn(string $d):bool=>preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)===1&&strtotime($d)!==false;
            if($valid($from)&&$valid($to)&&$from<=$to){$dateSql=' AND occurred_at BETWEEN ? AND ?';$dateParams=[$from,$to];$openingSql='?';}
            else{$period='30d';$from=null;$to=null;$dateSql=' AND occurred_at>=DATE_SUB(CURDATE(), INTERVAL 30 DAY)';$openingSql='DATE_SUB(CURDATE(), INTERVAL 30 DAY)';}
        }elseif($period==='7d'){$dateSql=' AND occurred_at>=DATE_SUB(CURDATE(), INTERVAL 7 DAY)';$openingSql='DATE_SUB(CURDATE(), INTERVAL 7 DAY)';}
        elseif($period==='30d'){$dateSql=' AND occurred_at>=DATE_SUB(CURDATE(), INTERVAL 30 DAY)';$openingSql='DATE_SUB(CURDATE(), INTERVAL 30 DAY)';}
        elseif($period==='90d'){$dateSql=' AND occurred_at>=DATE_SUB(CURDATE(), INTERVAL 90 DAY)';$openingSql='DATE_SUB(CURDATE(), INTERVAL 90 DAY)';}
        elseif($period==='ytd'){$dateSql=' AND occurred_at>=MAKEDATE(YEAR(CURDATE()),1)';$openingSql='MAKEDATE(YEAR(CURDATE()),1)';}
        $type=(string)$r->query->get('type','all');
        if(!in_array($type,['all','income','expense'],true))$type='all';
        $typeSql=$type==='all'?'':' AND type=?';$operationParams=$dateParams;
        if($type!=='all')$operationParams[]=$type;
        $grouping="DATE_FORMAT(occurred_at,'%Y-%m')";
        if(in_array($period,['7d','30d','90d'],true))$grouping="DATE_FORMAT(occurred_at,'%m-%d')";
        elseif($period==='custom'&&$from&&$to&&(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days<=180)$grouping="DATE_FORMAT(occurred_at,'%m-%d')";
        $months=$this->db->fetchAllAssociative("SELECT $grouping label, SUM(CASE WHEN type='income' THEN amount ELSE 0 END) income, SUM(CASE WHEN type='expense' THEN amount ELSE 0 END) expenses FROM financial_operation WHERE category_id IN ($in)$dateSql$typeSql GROUP BY $grouping ORDER BY MIN(occurred_at)",$operationParams);
        $openingCents=0;
        if($openingSql!==null){$openingParams=$period==='custom'?[$from]:[];if($type!=='all')$openingParams[]=$type;$opening=$this->db->fetchAssociative("SELECT COALESCE(SUM(CASE WHEN type='income' THEN amount ELSE 0 END),0) income,COALESCE(SUM(CASE WHEN type='expense' THEN amount ELSE 0 END),0) expenses FROM financial_operation WHERE category_id IN ($in) AND occurred_at<$openingSql$typeSql",$openingParams)?:[];$openingCents=(Money::parse((string)($opening['income']??'0'))??0)-(Money::parse((string)($opening['expenses']??'0'))??0);}
        $balanceCents=$openingCents;
        foreach($months as &$month){$balanceCents+=(Money::parse((string)($month['income']??'0'))??0)-(Money::parse((string)($month['expenses']??'0'))??0);$month['balance']=Money::formatSigned($balanceCents);}unset($month);
        $expenseDateSql=str_replace('occurred_at','f.occurred_at',$dateSql);
        $byCat=$type==='income'?[]:$this->db->fetchAllAssociative("SELECT c.name, SUM(f.amount) amount FROM financial_operation f JOIN category c ON c.id=f.category_id WHERE f.type='expense' AND f.category_id IN ($in)$expenseDateSql GROUP BY c.id ORDER BY amount DESC",$dateParams);
        $activeStatus="COALESCE(i.status,'') NOT IN ('Vendu','Archivé')";
        $values=$this->db->fetchAllAssociative("SELECT c.name, COALESCE(SUM(i.current_value*i.quantity),0) value, COALESCE(SUM(CASE WHEN i.purchase_price IS NOT NULL THEN i.purchase_price*i.quantity ELSE 0 END),0) invested, COALESCE(SUM(CASE WHEN i.purchase_price IS NOT NULL AND i.current_value IS NOT NULL THEN (i.current_value-i.purchase_price)*i.quantity ELSE 0 END),0) gain FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in) AND $activeStatus GROUP BY c.id ORDER BY value DESC");
        $stock=$this->db->fetchAllAssociative("SELECT c.name,COUNT(i.id) item_count,COALESCE(SUM(i.quantity),0) quantity FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in) AND $activeStatus GROUP BY c.id ORDER BY quantity DESC");
        $movementDateSql=str_replace('occurred_at','s.occurred_at',$dateSql);
        $stockMovements=$this->db->fetchAllAssociative("SELECT $grouping label,SUM(CASE WHEN s.quantity_delta>0 THEN s.quantity_delta ELSE 0 END) entries,SUM(CASE WHEN s.quantity_delta<0 THEN -s.quantity_delta ELSE 0 END) exits FROM stock_movement s JOIN vault_item i ON i.id=s.item_id JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in)$movementDateSql GROUP BY $grouping ORDER BY MIN(s.occurred_at)",$dateParams);
        $itemDateSql=str_replace('occurred_at','DATE(i.updated_at)',$dateSql);
        $sold=$this->db->fetchAllAssociative("SELECT c.name,COUNT(i.id) item_count,COALESCE(SUM(i.quantity),0) quantity FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in) AND i.status='Vendu'$itemDateSql GROUP BY c.id ORDER BY quantity DESC",$dateParams);
        $dormant=$this->db->fetchAllAssociative("SELECT c.name,COUNT(i.id) item_count,COALESCE(SUM(i.quantity),0) quantity FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in) AND $activeStatus AND i.updated_at<DATE_SUB(NOW(),INTERVAL 90 DAY) GROUP BY c.id ORDER BY quantity DESC");
        return $this->render('app/stats.html.twig',['categories'=>$categories,'months'=>$months,'byCat'=>$byCat,'values'=>$values,'stock'=>$stock,'stockMovements'=>$stockMovements,'sold'=>$sold,'dormant'=>$dormant,'period'=>$period,'from'=>$from,'to'=>$to,'selectedCategory'=>$categoryId,'type'=>$type]);
    }

    #[Route('/search', name:'app_search', methods:['GET'])]
    public function search(Request $r): Response
    {
        $u=$this->u();$q=mb_substr(trim((string)$r->query->get('q','')),0,100);$categories=$this->categories($u);$ids=array_map('intval',array_column($categories,'id'));$in=$ids?implode(',',array_map('intval',$ids)):'0';$matches=[];$items=[];$files=[];$operations=[];
        if(mb_strlen($q)>=2){$like='%'.$q.'%';$matches=array_values(array_filter($categories,static fn(array $c):bool=>mb_stripos($c['name'],$q)!==false));$items=$this->db->fetchAllAssociative("SELECT i.id,i.title,i.description,c.id category_id,c.name category_name FROM vault_item i JOIN vault_list l ON l.id=i.list_id JOIN category c ON c.id=l.category_id WHERE c.id IN ($in) AND (i.title LIKE ? OR COALESCE(i.description,'') LIKE ?) ORDER BY i.updated_at DESC LIMIT 50",[$like,$like]);$files=$this->db->fetchAllAssociative("SELECT id,original_name,category_id,folder_name FROM stored_file WHERE category_id IN ($in) AND (original_name LIKE ? OR COALESCE(folder_name,'') LIKE ?) ORDER BY id DESC LIMIT 50",[$like,$like]);foreach($files as &$file)$file['can_download']=$this->access->can($u,(int)$file['category_id'],'download');unset($file);$operations=$this->db->fetchAllAssociative("SELECT id,label,category_id,amount,type,occurred_at FROM financial_operation WHERE category_id IN ($in) AND label LIKE ? ORDER BY occurred_at DESC LIMIT 50",[$like]);}
        return $this->render('app/search.html.twig',['categories'=>$categories,'q'=>$q,'matches'=>$matches,'items'=>$items,'files'=>$files,'operations'=>$operations]);
    }

    #[Route('/history', name:'app_history', methods:['GET'])]
    public function history(Request $r): Response
    {
        $u=$this->u(); $ids=array_map('intval',array_column($this->categories($u),'id')); $in=$ids?implode(',',$ids):'0'; $q=trim((string)$r->query->get('q'));
        $rows=$this->db->fetchAllAssociative("SELECT f.*,c.name category_name,i.title item_title,u.display_name FROM financial_operation f LEFT JOIN category c ON c.id=f.category_id LEFT JOIN vault_item i ON i.id=f.item_id LEFT JOIN app_user u ON u.id=f.user_id WHERE f.category_id IN ($in) AND (f.label LIKE ? OR COALESCE(i.title,'') LIKE ?) ORDER BY f.occurred_at DESC,f.id DESC LIMIT 250",['%'.$q.'%','%'.$q.'%']);
        return $this->render('app/history.html.twig',['categories'=>$this->categories($u),'rows'=>$rows,'q'=>$q]);
    }

    #[Route('/documents/upload/{categoryId}', name:'file_upload', methods:['POST'])]
    public function upload(int $categoryId, Request $r): Response
    {
        $u=$this->u(); $this->access->require($u,$categoryId,'create'); if (!$this->check($r,'upload-'.$categoryId)) throw $this->createAccessDeniedException();
        $upload=$r->files->get('file'); if (!$upload || !$upload->isValid() || $upload->getSize()>20*1024*1024) { $this->addFlash('error','Fichier invalide ou supérieur à 20 Mo.'); return $this->redirectToRoute('category_show',['id'=>$categoryId]); }
        $itemId=(int)$r->request->get('item_id',0);if($itemId>0){$item=$this->db->fetchAssociative('SELECT i.id,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$itemId]);if(!$item||(int)$item['category_id']!==$categoryId)throw $this->createAccessDeniedException();$this->access->require($u,$categoryId,'edit');}
        $folder=trim((string)$r->request->get('folder_name',''));if(mb_strlen($folder)>120){$this->addFlash('error','Le nom du dossier ne peut pas dépasser 120 caractères.');return $this->redirectToRoute('category_show',['id'=>$categoryId]);}
        $ext=strtolower($upload->getClientOriginalExtension()); $allowed=['pdf','jpg','jpeg','png','webp','txt','csv','docx','xlsx']; $size=(int)$upload->getSize(); $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($upload->getPathname()) ?: 'application/octet-stream'; $mimeMap=['pdf'=>['application/pdf'],'jpg'=>['image/jpeg'],'jpeg'=>['image/jpeg'],'png'=>['image/png'],'webp'=>['image/webp'],'txt'=>['text/plain'],'csv'=>['text/plain','text/csv','application/csv'],'docx'=>['application/zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'],'xlsx'=>['application/zip','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']]; $valid=in_array($ext,$allowed,true) && in_array($mime,$mimeMap[$ext]??[],true); if($valid && in_array($ext,['docx','xlsx'],true)) { $zip=new \ZipArchive(); $valid=$zip->open($upload->getPathname())===true && $zip->locateName('[Content_Types].xml')!==false && $zip->locateName($ext==='docx'?'word/document.xml':'xl/workbook.xml')!==false; if($zip->status===\ZipArchive::ER_OK)$zip->close(); } if (!$valid) { $this->addFlash('error','Le format réel du fichier ne correspond pas à un type autorisé.'); return $this->redirectToRoute('category_show',['id'=>$categoryId]); } $stored=bin2hex(random_bytes(24)).'.'.$ext; $dir=(str_starts_with((string)$this->getParameter('myvault.storage_dir'),'/')?(string)$this->getParameter('myvault.storage_dir'):$this->getParameter('kernel.project_dir').'/'.$this->getParameter('myvault.storage_dir'));  if (!is_dir($dir)) mkdir($dir,0700,true); $upload->move($dir,$stored);
        $this->db->insert('stored_file',['category_id'=>$categoryId,'item_id'=>$itemId?:null,'user_id'=>$u->id,'original_name'=>mb_substr($upload->getClientOriginalName(),0,255),'stored_name'=>$stored,'mime_type'=>$mime,'size_bytes'=>$size,'kind'=>'document','folder_name'=>$folder?:null,'created_at'=>date('Y-m-d H:i:s')]);
        $this->audit->log('file.uploaded',$u,['category_id'=>$categoryId,'item_id'=>$itemId?:null]); return $this->redirectToRoute('category_show',['id'=>$categoryId]);
    }

    #[Route('/items/{itemId}/images', name:'image_upload', methods:['POST'])]
    public function uploadImages(int $itemId, Request $r): Response
    {
        $u=$this->u(); $item=$this->db->fetchAssociative('SELECT i.*,l.category_id FROM vault_item i JOIN vault_list l ON l.id=i.list_id WHERE i.id=?',[$itemId]); if(!$item)throw $this->createNotFoundException(); $this->access->require($u,(int)$item['category_id'],'edit'); if(!$this->check($r,'images-'.$itemId))throw $this->createAccessDeniedException();
        $files=$r->files->all('images'); $storage=(string)$this->getParameter('myvault.storage_dir'); $dir=str_starts_with($storage,'/')?$storage:$this->getParameter('kernel.project_dir').'/'.$storage; if(!is_dir($dir))mkdir($dir,0700,true);
        foreach($files as $upload){ if(!$upload || !$upload->isValid() || (int)$upload->getSize()>20*1024*1024)continue; $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($upload->getPathname())?:''; $info=@getimagesize($upload->getPathname()); $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp']; if(!isset($types[$mime])||!$info||$info[0]>12000||$info[1]>12000)continue; $size=(int)$upload->getSize(); $ext=$types[$mime]; $stored=bin2hex(random_bytes(24)).'.'.$ext; $upload->move($dir,$stored); $this->db->insert('stored_file',['category_id'=>$item['category_id'],'item_id'=>$itemId,'user_id'=>$u->id,'original_name'=>mb_substr($upload->getClientOriginalName(),0,255),'stored_name'=>$stored,'mime_type'=>$mime,'size_bytes'=>$size,'kind'=>'image','created_at'=>date('Y-m-d H:i:s')]); }
        $this->audit->log('item.images_uploaded',$u,['item_id'=>$itemId]); return $this->redirectToRoute('category_show',['id'=>$item['category_id']]);
    }

    #[Route('/documents/{id}/delete', name:'file_delete', methods:['POST'])]
    public function deleteFile(int $id,Request $r): Response
    {
        $u=$this->u(); $f=$this->db->fetchAssociative('SELECT * FROM stored_file WHERE id=?',[$id]); if(!$f)throw $this->createNotFoundException(); if($f['category_id'])$this->access->require($u,(int)$f['category_id'],'delete'); elseif(!$u->admin)throw $this->createAccessDeniedException(); if(!$this->check($r,'delete-file-'.$id))throw $this->createAccessDeniedException();
        $category=$f['category_id']; $storage=(string)$this->getParameter('myvault.storage_dir'); $path=(str_starts_with($storage,'/')?$storage:$this->getParameter('kernel.project_dir').'/'.$storage).'/'.$f['stored_name']; $this->db->delete('stored_file',['id'=>$id]); if(is_file($path))unlink($path); $this->audit->log('file.deleted',$u,['file_id'=>$id]); return $this->redirectToRoute('category_show',['id'=>$category]);
    }

    #[Route('/documents/{id}/rename', name:'file_rename', methods:['POST'])]
    public function renameFile(int $id,Request $r): Response
    {
        $u=$this->u(); $f=$this->db->fetchAssociative('SELECT * FROM stored_file WHERE id=?',[$id]); if(!$f)throw $this->createNotFoundException(); if($f['category_id'])$this->access->require($u,(int)$f['category_id'],'edit'); elseif(!$u->admin)throw $this->createAccessDeniedException(); if(!$this->check($r,'rename-file-'.$id))throw $this->createAccessDeniedException(); $name=trim((string)$r->request->get('name')); if($name!=='' && mb_strlen($name)<=255)$this->db->update('stored_file',['original_name'=>$name],['id'=>$id]); return $this->redirectToRoute('category_show',['id'=>$f['category_id']]);
    }

    #[Route('/documents/{id}', name:'file_show', methods:['GET'])]
    public function downloadFile(int $id, Request $request): Response
    {
        $u=$this->u(); $f=$this->db->fetchAssociative('SELECT * FROM stored_file WHERE id=?',[$id]); if (!$f) throw $this->createNotFoundException(); if ($f['category_id']) $this->access->require($u,(int)$f['category_id'],'download'); elseif (!$u->admin) throw $this->createAccessDeniedException();
        $storage=(string)$this->getParameter('myvault.storage_dir'); $path=(str_starts_with($storage,'/')?$storage:$this->getParameter('kernel.project_dir').'/'.$storage).'/'.$f['stored_name']; if (!is_file($path)) throw $this->createNotFoundException(); $response=new BinaryFileResponse($path); $response->headers->set('Content-Type',$f['mime_type']); $raster=in_array($f['mime_type'],['image/jpeg','image/png','image/webp'],true); $inline=(bool)filter_var($request->query->get('inline'),FILTER_VALIDATE_BOOLEAN) && $raster && in_array($f['kind'],['image','document'],true); $response->setContentDisposition($inline?HeaderUtils::DISPOSITION_INLINE:HeaderUtils::DISPOSITION_ATTACHMENT,$f['original_name']); $response->headers->set('X-Content-Type-Options','nosniff'); return $response;
    }
}

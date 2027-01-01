import {appBasePath,appUrl} from './app-url';
import {UserAvatar} from './user-avatar';
import {Tr} from './lib';
import React, {useEffect,useRef,useState} from 'react';
import {createRoot} from 'react-dom/client';
import {flushSync} from 'react-dom';
import {subscribeSession,sessionChangeActive} from './session-sync';
import {BrowserRouter,Link,NavLink,Route,Routes,useLocation,useNavigate,Navigate} from 'react-router-dom';
import {LayoutGrid,Wallet,ShoppingBag,Repeat2,MessageCircle,Settings,LogOut,Search,Bell,Sun,Moon,Menu,X,ChevronDown,ShieldCheck,LifeBuoy,Command,Plus,ArrowUpRight,Users,Package,CreditCard,ChartNoAxesCombined,ScrollText,SlidersHorizontal,Check,Clock, Sparkles, Zap} from 'lucide-react';
import {api,authRevision,setAccountContext,invalidateAccountRequests,AppContext,Row,mmk,useApp,Loading,Toast,Action} from './lib';
import {usePriceRefresh} from './discount-schedule';
import {Store,ProductPage,WalletPage,Subscriptions,Profile,InfoPage} from './customer';
import {Chat,ChatLauncher} from './chat';
import {AuthLayout,AuthPage} from './auth';
const Notifications=React.lazy(()=>import('./notifications').then(module=>({default:module.Notifications})).catch(()=>({default:()=> <div className="empty" role="alert"><h1><Tr>Unable to load notifications</Tr></h1><button className="button" onClick={()=>location.reload()}><Tr>Try again</Tr></button></div>})));
const Orders=React.lazy(()=>import('./order-history').then(module=>({default:module.Orders})).catch(()=>({default:()=> <div className="empty" role="alert"><h1><Tr>Unable to load orders</Tr></h1><button className="button" onClick={()=>location.reload()}><Tr>Reload orders</Tr></button></div>})));
const Admin=React.lazy(()=>import('./admin').then(module=>({default:module.Admin})).catch(()=>({default:()=> <div className="empty" role="alert"><h1><Tr>Unable to load this workspace</Tr></h1><p><Tr>Reconnect and reload to open the admin panel.</Tr></p><button className="button" onClick={()=>location.reload()}><Tr>Reload workspace</Tr></button></div>})));
import '../css/app.css';
import '../css/storefront.css';
import '../css/compact.css';
import {ensureLanguage,translate} from './i18n';
import {EmailConfirmation} from './profile';
import {PwaStatus} from './pwa';
import {useDialogFocus} from './dialog-focus';
import {GuestLanguage} from './guest-language';

const customerNav=[['/','Discover',LayoutGrid],['/subscriptions','Subscriptions',Repeat2],['/orders','My orders',ShoppingBag],['/wallet','My wallet',Wallet]] as const;
const adminNav=[['/admin','Overview',ChartNoAxesCombined],['/admin/topups','Top-up requests',Wallet],['/admin/withdrawals','Withdrawals',Wallet],['/admin/orders','Orders',ShoppingBag],['/admin/products','Products',Package],['/admin/categories','Categories',LayoutGrid],['/admin/suppliers','Service providers',SlidersHorizontal],['/admin/subscriptions','Subscriptions',Repeat2],['/admin/funding','Supplier funding',Wallet],['/admin/users','Customers & staff',Users],['/admin/privacy','Account privacy',ShieldCheck],['/admin/payments','Payment methods',CreditCard],['/admin/ledger','Financial ledger',ScrollText],['/admin/reports','Reports',ChartNoAxesCombined],['/admin/chat','Support inbox',MessageCircle],['/admin/notifications','Notifications',Bell],['/admin/settings','Settings',Settings],['/admin/audit','Audit trail',ShieldCheck]] as const;

function App(){
 const requestSequence=useRef(0),identity=useRef<number|null>(null);
 const [boot,setBoot]=useState<Row|null>(null),[account,setAccount]=useState<Row>({orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]});
 const [toast,setToast]=useState<{message:string,type:string}|null>(null),[theme,setTheme]=useState(localStorage.getItem('nexa-theme') ?? (matchMedia('(prefers-color-scheme:dark)').matches?'dark':'light'));
 const [error,setError]=useState(''),[authBusy,setAuthBusy]=useState(false);
 const [languageBusy,setLanguageBusy]=useState(false),languageChange=useRef(false);
 const notify=(message:string,type='success')=>{setToast({message:translate(message,boot?.locale??boot?.user?.locale??'en'),type});window.setTimeout(()=>setToast(null),5500)};
 const emptyAccount=()=>({orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]});
 const sessionBlocked=useRef(false);
 const clearPrivate=(busy=false)=>{requestSequence.current++;identity.current=null;setAccountContext(null);setAuthBusy(busy);setAccount(emptyAccount());setToast(null);setBoot(previous=>previous?{...previous,user:null,sections:[],abilities:[]}:previous)};
 const refresh=async(verify=false)=>{
  if(sessionBlocked.current&&!verify)return false;
  const serial=++requestSequence.current,revision=authRevision();
  try{
   const guestLocale=localStorage.getItem('nexa-locale')==='my'?'my':'en';
   const b=await api('bootstrap'+(guestLocale==='my'?'?locale=my':''));await ensureLanguage(b.locale??b.user?.locale??'en');
   const a=b.user?await api('account','GET',undefined,{accountId:b.user.id}):emptyAccount();
   if(serial!==requestSequence.current||revision!==authRevision())return false;
   if(b.user&&a.user?.id!==b.user.id)throw new Error('Your account session changed. Reload before continuing.');
   if(identity.current!==null&&identity.current!==(b.user?.id??null)){invalidateAccountRequests();flushSync(()=>clearPrivate(true))}
   identity.current=b.user?.id??null;setAccountContext(identity.current);setAccount(a);setBoot(b);setError('');sessionBlocked.current=false;setAuthBusy(false);return true;
  }finally{if(serial===requestSequence.current&&!sessionBlocked.current)setAuthBusy(false)}
 };
 useEffect(()=>{
  const pending=new Map<string,ReturnType<typeof setTimeout>>(),completed=new Set<string>();let verification:ReturnType<typeof setTimeout>|undefined;
  const verify=()=>{
   if(!sessionBlocked.current||pending.size||sessionChangeActive())return;
   clearTimeout(verification);verification=setTimeout(()=>{if(pending.size||sessionChangeActive())return;refresh(true).catch(error=>{setError(error.message);setAuthBusy(false)})},50);
  };
  const unsubscribe=subscribeSession(signal=>{
   if(completed.has(signal.id))return;
   clearTimeout(verification);invalidateAccountRequests();sessionBlocked.current=true;flushSync(()=>{clearPrivate(true);setError('')});
   if(signal.phase==='start'){
    if(!pending.has(signal.id))pending.set(signal.id,setTimeout(()=>{setError('A session change could not be confirmed. Reload to check your current account.');setAuthBusy(false)},30000));
   }else{
    clearTimeout(pending.get(signal.id));pending.delete(signal.id);completed.add(signal.id);if(completed.size>128)completed.delete(completed.values().next().value!);verify();
   }
  });
  const clear=()=>clearPrivate(identity.current!==null);
  const expired=()=>{const busy=identity.current!==null;sessionBlocked.current=true;clearPrivate(busy);verify()};
  const failed=()=>{if(!sessionBlocked.current)setAuthBusy(false)};
  window.addEventListener('nexa:auth-changing',clear);window.addEventListener('nexa:auth-expired',expired);window.addEventListener('nexa:auth-failed',failed);window.addEventListener('nexa:session-settled',verify);
  refresh().catch(e=>setError(e.message));const timer=setInterval(()=>{if(document.visibilityState==='visible'&&identity.current)refresh().catch(()=>{})},15000);
  return()=>{unsubscribe();clearTimeout(verification);pending.forEach(clearTimeout);clearInterval(timer);window.removeEventListener('nexa:auth-changing',clear);window.removeEventListener('nexa:auth-expired',expired);window.removeEventListener('nexa:auth-failed',failed);window.removeEventListener('nexa:session-settled',verify)};
 },[]);
 usePriceRefresh(boot,refresh);
 const changeGuestLanguage=async(locale:string)=>{if(languageChange.current||boot?.user||!['en','my'].includes(locale))return;languageChange.current=true;setLanguageBusy(true);try{localStorage.setItem('nexa-locale',locale);await refresh()}finally{languageChange.current=false;setLanguageBusy(false)}};
 useEffect(()=>{document.documentElement.lang=boot?.locale??boot?.user?.locale??'en'},[boot?.locale,boot?.user?.locale]);
 useEffect(()=>{document.documentElement.dataset.theme=theme;localStorage.setItem('nexa-theme',theme);document.querySelector('meta[name="theme-color"]')?.setAttribute('content',theme==='dark'?'#0f1b2d':'#20395b')},[theme]);

 return <AppContext.Provider value={{boot,account,refresh,notify,theme,setTheme,changeGuestLanguage,languageBusy,t:(text:string,values?:Record<string,string|number>)=>translate(text,boot?.locale??boot?.user?.locale??'en',values)}}>{error?<div className="empty"><h1><Tr>We couldn’t connect</Tr></h1><p><Tr>{error}</Tr></p><button className="button" onClick={()=>location.reload()}><Tr>Try again</Tr></button></div>:boot&&!authBusy?<Shell key={boot.user?.id??'guest'}/>:<Loading/>}<Toast toast={toast}/><PwaStatus/></AppContext.Provider>
}
function Shell(){
 const {boot,account,refresh,notify,theme,setTheme,t}=useApp(),[drawer,setDrawer]=useState(false),[search,setSearch]=useState('');
 const location=useLocation(),navigate=useNavigate(),admin=location.pathname.startsWith('/admin'),user=boot.user;
 const authRoute=['/login','/register','/forgot-password','/admin/login','/admin/forgot-password'].includes(location.pathname)||/^\/(?:admin\/)?reset-password\/[^/]+$/.test(location.pathname);
 const sidebar=useRef<HTMLElement>(null),returnToMenu=useRef(true),previousPath=useRef(location.pathname),pendingRouteFocus=useRef<string|null>(null);
 const [mobile,setMobile]=useState(()=>matchMedia('(max-width:1023px)').matches),[announcement,setAnnouncement]=useState('');
 useDialogFocus(sidebar,mobile&&drawer,()=>setDrawer(false),()=>returnToMenu.current);
 useEffect(()=>{const media=matchMedia('(max-width:1023px)'),change=()=>{const hadFocus=sidebar.current?.contains(document.activeElement);setMobile(media.matches);if(!media.matches)setDrawer(false);else if(hadFocus)requestAnimationFrame(()=>document.querySelector<HTMLElement>('.mobile-menu')?.focus())};media.addEventListener('change',change);return()=>media.removeEventListener('change',change)},[]);
 const unread=account.notifications_unread??account.notifications.filter((n:Row)=>!n.read_at).length;
 const titles:Record<string,string>={'/':'Discover','/wallet':'My wallet','/orders':'My orders','/subscriptions':'Subscriptions','/chat':'Support chat','/account':'Account settings','/notifications':'Notifications','/help':'Help center','/terms':'Terms and refund policy','/privacy':'Privacy policy','/login':'Sign in','/register':'Create account','/forgot-password':'Reset password','/admin/login':'Admin sign in','/admin/forgot-password':'Reset admin password'};
 const title=authRoute?(titles[location.pathname]??'Set a new password'):admin?'Admin workspace':titles[location.pathname] ?? (location.pathname.startsWith('/products/')?'Product details':'Your digital workspace');
 const pageLabel=t(authRoute?title:admin?(adminNav.find(([path])=>path===location.pathname)?.[1]??'Admin workspace'):title);
 useEffect(()=>{document.title=pageLabel+' | '+boot.store.name},[pageLabel,boot.store.name]);
 useEffect(()=>{const logo=boot.store.logo_url,icon=logo?logo.replace('/store/logo','/store/icons/192'):appUrl('favicon-32.png?v=monelix-frame-v2');const link=document.querySelector<HTMLLinkElement>('link[rel="icon"]');link?.setAttribute('href',icon);link?.setAttribute('type','image/png');document.querySelector<HTMLLinkElement>('link[rel="apple-touch-icon"]')?.setAttribute('href',logo?icon:appUrl('icon-192.png?v=monelix-frame-v2'))},[boot.store.logo_url]);
 useEffect(()=>{if(previousPath.current!==location.pathname){previousPath.current=location.pathname;pendingRouteFocus.current=location.pathname;returnToMenu.current=false;setDrawer(false);setAnnouncement(pageLabel);window.scrollTo(0,0)}if(drawer||pendingRouteFocus.current!==location.pathname)return;const frame=requestAnimationFrame(()=>{pendingRouteFocus.current=null;document.querySelector<HTMLElement>('#main-content')?.focus({preventScroll:true})});return()=>cancelAnimationFrame(frame)},[location.pathname,drawer]);
 if(authRoute)return <AuthLayout><Routes>
  <Route path="/login" element={<AuthPage key="customer-login"/>}/>
  <Route path="/register" element={<AuthPage key="customer-register" register/>}/>
  <Route path="/forgot-password" element={<AuthPage key="customer-forgot" forgot/>}/>
  <Route path="/reset-password/:token" element={<AuthPage key={location.pathname} reset/>}/>
  <Route path="/admin/login" element={<AuthPage key="admin-login" admin/>}/>
  <Route path="/admin/forgot-password" element={<AuthPage key="admin-forgot" admin forgot/>}/>
  <Route path="/admin/reset-password/:token" element={<AuthPage key={location.pathname} admin reset/>}/>
 </Routes></AuthLayout>;
 return <div className={'app-shell '+(admin?'admin-shell':'client-shell')} onClickCapture={event=>{if(event.target instanceof Element){const button=event.target.closest('button');if(button&&!button.disabled)button.focus({preventScroll:true})}}}>
  <a className="skip-link" href="#main-content" tabIndex={0} onClick={event=>{event.preventDefault();document.querySelector<HTMLElement>('#main-content')?.focus()}}><Tr>Skip to content</Tr></a>
  <div className="sr-only" role="status" aria-live="polite" aria-atomic="true">{announcement}</div>
  {mobile&&drawer&&<div className="nav-scrim" data-dialog-backdrop aria-hidden="true" onClick={()=>setDrawer(false)}/>}
  <aside ref={sidebar} id="primary-navigation" className={'sidebar '+(mobile&&drawer?'open':'')} hidden={mobile&&!drawer} role={mobile&&drawer?'dialog':undefined} aria-modal={mobile&&drawer?true:undefined} aria-label={t('Main navigation')} tabIndex={-1}>
   <div className="sidebar-mobile-heading"><strong><Tr>Menu</Tr></strong><button className="icon-button" aria-label={t('Close menu')} onClick={()=>setDrawer(false)}><X/></button></div>
   <Link to={admin?'/admin':'/'} className="wordmark"><img src={appUrl('icon-192.png?v=monelix-frame-v2')} alt=""/><span className="brand-name" title={boot.store.name}>{boot.store.name}<span className="brand-dot"><Tr>.</Tr></span></span>{admin&&<small><Tr>ADMIN</Tr></small>}</Link>
   <div className="workspace-label">{t(admin?'WORKSPACE':'YOUR DIGITAL SPACE')}</div>
   <GuestLanguage/>
   <nav>{(admin?adminNav.filter(([path])=>boot.sections.includes(path.split('/')[2]??'overview')):customerNav).map(([path,label,Icon])=><NavLink key={path} to={path} end={path==='/'||path==='/admin'}><Icon size={20}/><span>{t(label)}</span>{path==='/subscriptions'&&account.subscriptions.length>0&&<small>{account.subscriptions.length}</small>}{path==='/admin/chat'&&account.chat_unread>0&&<small>{account.chat_unread}</small>}</NavLink>)}</nav>
   {!admin&&<><div className="workspace-label lower"><Tr>HELP & ACCOUNT</Tr></div><nav><NavLink to="/chat"><MessageCircle size={20}/><span><Tr>Chat with support</Tr></span>{account.chat_unread>0&&<small>{account.chat_unread}</small>}</NavLink><NavLink to="/account"><Settings size={20}/><span><Tr>Account settings</Tr></span></NavLink></nav><div className="sidebar-promo"><Wallet size={21}/><strong><Tr>My wallet</Tr></strong><p><Tr>Local payments, all in MMK.</Tr></p><Link to="/wallet" className="button small"><Tr>Top up wallet </Tr><Plus size={15}/></Link></div></>}
   <div className="sidebar-bottom"><Link to={admin?'/':'/help'}><LifeBuoy size={18}/>{t(admin?'Back to storefront':'Help center')}</Link>{user?<button onClick={async()=>{try{await api('auth/logout','POST');await refresh();navigate(user.role==='customer'?'/login':'/admin/login');notify(t('You have been signed out.'))}catch{await refresh().catch(()=>{});notify(t('Could not confirm sign-out. Reconnect and try again.'),'error')}}}><LogOut size={18}/><Tr>Sign out</Tr></button>:<Link to="/login"><LogOut size={18}/><Tr>Sign in</Tr></Link>}<span><Tr>© </Tr>{new Date().getFullYear()}{' '}{boot.store.name}<Tr>. All rights reserved.</Tr></span></div>
  </aside>
  <div className="main-shell">
   <header className="topbar"><div className="topbar-title"><button className="icon-button mobile-menu" aria-label={t('Open menu')} aria-expanded={mobile&&drawer} aria-controls="primary-navigation" onClick={()=>{returnToMenu.current=true;setDrawer(true)}}><Menu/></button>{!admin&&<Link className="compact-brand" to="/"><img alt="" src={boot.store.logo_url??appUrl("icon-192.png")}/>{boot.store.name}</Link>}<span>{t(title)}</span><span className="breadcrumb"><Tr>/ </Tr><b>{t(admin?'Manage your business':'Explore possibilities')}</b></span></div><div className="topbar-actions"><button className="icon-button" aria-label={t(theme==='light'?'Use dark theme':'Use light theme')} onClick={()=>setTheme(theme==='light'?'dark':'light')}>{theme==='light'?<Moon size={19}/>:<Sun size={19}/>}</button><Link to={boot.staff?'/admin/notifications':'/notifications'} className="icon-button notification-button" aria-label={t('Notifications, {count} unread',{count:unread})}><Bell size={20}/>{unread>0&&<i/>}</Link><span className="header-divider"/>{user?<Link className="profile-chip" to="/account"><UserAvatar user={user}/><span><strong>{user.name}</strong><small>{t(admin?user.role.replace('_',' '):'Personal account')}</small></span><ChevronDown size={15}/></Link>:<Link to="/login" className="button small"><Tr>Sign in</Tr></Link>}</div></header>
   {boot.store.financial_maintenance&&<div className="notice" role="status"><Tr>Financial maintenance is active. New financial activity is temporarily unavailable; existing requests are still being processed.</Tr></div>}
   {boot.store.notice&&<div className="notice">{boot.store.notice}</div>}
   {user&&!user.email_verified_at&&<div className="notice"><Tr>Verify your email to activate wallet purchases. </Tr><Action className="text-button" onClick={async()=>{await api('auth/verification','POST');notify(t('Verification email sent.'))}}><Tr>Send verification email</Tr></Action></div>}
   <main id="main-content" className="page-content" tabIndex={-1}><Routes>
    <Route path="/" element={<Store/>}/><Route path="/products/:slug" element={<ProductPage/>}/>
    <Route path="/wallet" element={<Protected><WalletPage/></Protected>}/><Route path="/orders" element={<Protected><React.Suspense fallback={<Loading/>}><Orders/></React.Suspense></Protected>}/><Route path="/orders/:id" element={<Protected><React.Suspense fallback={<Loading/>}><Orders/></React.Suspense></Protected>}/>
    <Route path="/subscriptions" element={<Protected><Subscriptions/></Protected>}/><Route path="/account" element={<Protected><Profile/></Protected>}/><Route path="/notifications" element={<Protected><React.Suspense fallback={<Loading/>}>{boot.staff?<Navigate replace to={'/admin/notifications'+location.search}/>:<Notifications/>}</React.Suspense></Protected>}/><Route path="/chat" element={<Protected><Chat/></Protected>}/>
    <Route path="/email/change/:user" element={<EmailConfirmation/>}/>
    <Route path="/admin/notifications" element={<Protected staff><React.Suspense fallback={<Loading/>}><Notifications admin/></React.Suspense></Protected>}/><Route path="/admin/*" element={<Protected staff><React.Suspense fallback={<Loading/>}><Admin/></React.Suspense></Protected>}/><Route path="/help" element={<InfoPage/>}/><Route path="/terms" element={<InfoPage kind="terms"/>}/><Route path="/privacy" element={<InfoPage kind="privacy"/>}/><Route path="*" element={<div className="empty"><h1><Tr>Page not found</Tr></h1><Link to="/" className="button"><Tr>Explore products</Tr></Link></div>}/>
   </Routes></main>
   <footer className="footer"><span><ShieldCheck size={15}/><Tr>Secure payments. Human support. Digital possibilities.</Tr></span><div><GuestLanguage/><Link to="/terms"><Tr>Terms</Tr></Link><Link to="/privacy"><Tr>Privacy</Tr></Link><Link to="/chat"><Tr>Contact support</Tr></Link>{user&&boot.sections?.length>0&&<Link to="/admin"><Tr>Admin panel</Tr></Link>}</div></footer>
  </div>
  {!admin&&user&&location.pathname!=='/chat'&&<ChatLauncher/>}
  {!admin&&<nav className="bottom-nav" aria-label={t('Mobile navigation')}>{customerNav.map(([path,label,Icon])=><NavLink end={path==='/'} to={path} key={path}><Icon size={21}/><span>{t(label==='My orders'?'Orders':label==='My wallet'?'Wallet':label)}</span></NavLink>)}</nav>}
 </div>
}
function Protected({children,staff=false}:{children:React.ReactNode,staff?:boolean}){const {boot}=useApp();const location=useLocation();if(!boot.user)return <Navigate replace to={(staff?'/admin/login':'/login')+'?redirect='+encodeURIComponent(location.pathname+location.search)}/>;if(staff&&location.pathname==='/admin'&&boot.sections?.length&&!boot.sections.includes('overview'))return <Navigate replace to={'/admin/'+boot.sections[0]}/>;if(staff&&(!boot.sections?.length||!boot.sections.includes(location.pathname.split('/')[2]??'overview')))return <div className="empty"><h1><Tr>Access restricted</Tr></h1><p><Tr>This area is available to authorized staff.</Tr></p></div>;return <>{children}</>}

createRoot(document.getElementById('root')!).render(<BrowserRouter basename={appBasePath||'/'}><App/></BrowserRouter>);

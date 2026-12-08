import {appUrl} from './app-url';
import React,{useState} from 'react';
import {Link,useLocation,useNavigate,useParams} from 'react-router-dom';
import {ArrowLeft,Moon,ShieldCheck,Sparkles,Sun} from 'lucide-react';
import {Action,api,Field,FormValidation,Tr,useApp} from './lib';
import {GuestLanguage} from './guest-language';
import {ProductIcon} from './customer';

export function AuthLayout({children}:{children:React.ReactNode}){
 const {boot,theme,setTheme,t}=useApp(),location=useLocation(),admin=location.pathname.startsWith('/admin/');
 return <div className={'auth-shell'+(admin?' staff-auth-shell':'')}>
  <a className="skip-link" href="#main-content"><Tr>Skip to content</Tr></a>
  <header className="auth-header">
   <Link to="/" className="auth-brand"><img src={boot.store.logo_url??appUrl('icon.svg')} alt=""/><span title={boot.store.name}>{boot.store.name}</span></Link>
   <div className="auth-header-actions"><GuestLanguage/><button type="button" className="icon-button" aria-label={t(theme==='light'?'Use dark theme':'Use light theme')} onClick={()=>setTheme(theme==='light'?'dark':'light')}>{theme==='light'?<Moon size={18}/>:<Sun size={18}/>}</button><Link to="/" className="auth-back-link"><ArrowLeft size={16}/><span><Tr>Back to storefront</Tr></span></Link></div>
  </header>
  <main id="main-content" className="auth-main" tabIndex={-1}>{children}</main>
  <footer className="auth-footer"><span>{boot.store.name}</span><Link to="/terms"><Tr>Terms</Tr></Link><Link to="/privacy"><Tr>Privacy</Tr></Link></footer>
 </div>;
}

function loginDestination(requested:string|null,admin:boolean):string{
 const fallback=admin?'/admin':'/';
 if(!requested||/[\\\u0000-\u001f\u007f]/.test(requested))return fallback;
 const path=requested.split(/[?#]/)[0];
 const allowed=admin?/^\/admin(?:\/[a-z-]+)?$/.test(path)&&!['/admin/login','/admin/forgot-password'].includes(path):/^\/(?:wallet|orders(?:\/\d+)?|subscriptions|account|notifications|chat|products\/[a-z0-9-]+)?$/.test(path);
 return allowed?requested:fallback;
}

export function AuthPage({register=false,forgot=false,reset=false,admin=false}:{register?:boolean,forgot?:boolean,reset?:boolean,admin?:boolean}){
 const {refresh,notify,boot,t}=useApp(),navigate=useNavigate(),{token}=useParams(),location=useLocation();
 const [email,setEmail]=useState(new URLSearchParams(location.search).get('email')??''),[password,setPassword]=useState(''),[name,setName]=useState('');
 const googleErrors:Record<string,string>={customers_only:'Google sign-in is available to customers only.',unavailable:'Google sign-in is not configured yet.',expired:'Google sign-in expired. Please try again.',cancelled:'Google sign-in was cancelled.',failed:'Could not sign in with Google. Please try again.',unverified:'Google must verify your email address before you can sign in.',account_exists:'Sign in with your password, then connect Google from Account settings.',staff_only:'Sign in to an existing staff account and connect Google from Account settings.',inactive:'This account is not active. Contact support.',wrong_workspace:'Use the sign-in page for your account type.',link_mismatch:'Choose the Google account with the same email address as your signed-in account.',sign_in_first:'Sign in before connecting your Google account.'};
 const googleError=new URLSearchParams(location.search).get('google_error');
 const googleParams=new URLSearchParams({locale:boot.locale??'en',workspace:admin?'staff':'customer',redirect:new URLSearchParams(location.search).get('redirect')??(admin?'/admin':'/')});
 const loginPath=admin?'/admin/login':'/login',forgotPath=admin?'/admin/forgot-password':'/forgot-password';
 const submit=async()=>{
  if(forgot){await api('auth/forgot-password','POST',{email});notify('If the account exists, a reset link has been sent.');return}
  if(reset){await api('auth/reset-password','POST',{email,password,password_confirmation:password,token});notify('Password reset. Please sign in.');navigate(loginPath,{replace:true});return}
  await api(register?'auth/register':admin?'auth/admin/login':'auth/login','POST',{name,email,password,password_confirmation:password,...register?{locale:boot.locale??'en'}:{}});
  await refresh();
  navigate(register?'/':loginDestination(new URLSearchParams(location.search).get('redirect'),admin),{replace:true});
  notify(register?t('Welcome to {store}. Check your email to verify your account.',{store:boot.store.name}):t('Welcome back!'));
 };
 return <div className="auth-layout">
  <section className="auth-intro">
   <span className="hero-label">{admin?<ShieldCheck size={15}/>:<Sparkles size={15}/>}<Tr>{admin?'STAFF ACCESS':'A LITTLE MORE POSSIBILITY'}</Tr></span>
   {admin?<><h1><Tr>Manage your digital storefront</Tr></h1><p><Tr>Sign in to manage products, payments and customer support.</Tr></p><div className="auth-staff-note"><ShieldCheck size={20}/><p><Tr>Only authorized staff accounts can access the admin workspace.</Tr></p></div></>:<><h1><Tr>Your best work</Tr>{' '}<br/><Tr>starts with</Tr>{' '}<br/><span><Tr>better tools.</Tr></span></h1><p><Tr>One account for the digital services you love.</Tr><br/><Tr>Simple payments. Helpful humans. More possibility.</Tr></p><div className="auth-icons">{boot.products.slice(0,3).map((product:any)=><ProductIcon key={product.id} product={product}/>)}</div></>}
  </section>
  <section className="panel auth-form">
   <span className="eyebrow store-brand-text"><Tr values={{store:boot.store.name}}>{'WELCOME TO {store}'}</Tr></span>
   <h2>{t(forgot?'Forgot your password?':reset?'Set a new password':register?'Start something great':admin?'Admin sign in':'Good to see you again')}</h2>
   <p>{t(forgot?'We’ll send you a secure reset link.':register?'Create your account and unlock your digital essentials.':admin?'Use your staff account to open the admin workspace.':'Sign in to your digital workspace.')}</p>
   {googleError&&<div className="info-box warning" role="alert">{t(googleErrors[googleError]??googleErrors.failed)}</div>}
   {!admin&&!forgot&&!reset&&<div className="google-auth"><a role="link" aria-label={t('Continue with Google')} className={'button secondary full'+(!boot.google_enabled?' disabled-link':'')} aria-disabled={!boot.google_enabled} tabIndex={boot.google_enabled?0:-1} href={boot.google_enabled?appUrl('auth/google/redirect?'+googleParams):undefined}><span className="google-mark" aria-hidden="true">G</span><Tr>Continue with Google</Tr></a>{!boot.google_enabled&&<small><Tr>Google sign-in is not configured yet.</Tr></small>}<div className="auth-divider"><Tr>or continue with email</Tr></div></div>}
   <FormValidation onSubmit={submit}><form>
    {register&&<Field name="name" label="Full name"><input required value={name} onChange={event=>setName(event.target.value)} autoComplete="name"/></Field>}
    <Field name="email" label="Email address"><input required type="email" value={email} onChange={event=>setEmail(event.target.value)} autoComplete={register?'email':'username'} placeholder="you@example.com"/></Field>
    {!forgot&&<Field name="password" aliases={['password_confirmation']} label="Password" hint={register||reset?'At least 10 characters; up to 72 bytes. Unicode characters may use more than one byte.':undefined}><input required minLength={register||reset?10:1} type="password" value={password} onChange={event=>setPassword(event.target.value)} autoComplete={register||reset?'new-password':'current-password'}/></Field>}
    <Action type="submit" className="button full" onClick={submit}>{t(forgot?'Send reset link':reset?'Reset password':register?'Create account':admin?'Sign in to admin':'Sign in')}</Action>
   </form></FormValidation>
   <div className="auth-links">
    {forgot||reset?<Link to={loginPath}><Tr>Back to sign in</Tr></Link>:<><Link to={forgotPath}><Tr>Forgot password?</Tr></Link>{!admin&&<Link to={register?'/login':'/register'}>{t(register?'Already have an account? Sign in':'New here? Create an account')}</Link>}</>}
   </div>
  </section>
 </div>;
}

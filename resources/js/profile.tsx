import {translate} from './i18n';
import React,{useState} from 'react';
import {Link,useLocation,useNavigate} from 'react-router-dom';
import {FormValidation,Action,api,csrfToken,date,Field,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';
import {AccountClosureSettings} from './account-privacy';

const emailCategories:Record<string,string>={orders:'Purchase and delivery updates',wallet:'Top-up and wallet updates',subscriptions:'Subscription and renewal updates',chat:'Unread support replies'};

export function Profile(){
 const {boot,refresh,notify,t}=useApp();
 const [name,setName]=useState(boot.user.name),[phone,setPhone]=useState(boot.user.phone??''),[locale,setLocale]=useState(boot.user.locale);
 const [current,setCurrent]=useState(''),[password,setPassword]=useState('');
 const [email,setEmail]=useState(''),[emailPassword,setEmailPassword]=useState(''),[requested,setRequested]=useState(false);
 const [preferences,setPreferences]=useState<Row>(()=>Object.fromEntries(Object.keys(emailCategories).map(key=>[key,boot.user.notification_preferences?.[key]??true])));
 const [sessions,setSessions]=useState<Row[]|null>(null);
 return <><PageHeading title="Your account, your way" description="Manage your profile, preferences and security."/><div className="profile-grid">
  <FormValidation><section className="panel form-panel"><h2><Tr>Personal details</Tr></h2>
   <Field name="name" label="Full name"><input value={name} onChange={e=>setName(e.target.value)} autoComplete="name"/></Field>
   <Field name="current_email" label="Email address"><input value={boot.user.email} disabled type="email"/></Field>
   <Field name="phone" label="Phone number"><input value={phone} onChange={e=>setPhone(e.target.value)} autoComplete="tel"/></Field>
   <Field name="locale" label="Preferred language"><select value={locale} onChange={e=>setLocale(e.target.value)}><option value="en">English</option><option value="my">မြန်မာ</option></select></Field>
   <Action onClick={async()=>{await api('me','PATCH',{name,phone,locale});await refresh();notify(translate('Profile saved.',locale))}}><Tr>Save changes</Tr></Action>
   <hr/><h3><Tr>Change email address</Tr></h3><p><Tr>Your current address stays active until you confirm the new address. Confirmation links expire after 30 minutes.</Tr></p>
   <Field name="email" label="New email address"><input type="email" value={email} onChange={e=>setEmail(e.target.value)} autoComplete="email"/></Field>
   <Field name="password" label="Password to authorize email change"><input type="password" value={emailPassword} onChange={e=>setEmailPassword(e.target.value)} autoComplete="current-password"/></Field>
   <Action className="button secondary" disabled={!email||!emailPassword} onClick={async()=>{await api('me/email','POST',{email,password:emailPassword});setEmailPassword('');setRequested(true);notify(t('Confirmation sent to your new email address.'))}}><Tr>Send email confirmation</Tr></Action>
   {requested&&<p role="status"><Tr>Check your new inbox. Requesting another change replaces the previous link.</Tr></p>}
   <Action className="text-button" onClick={async()=>{await api('me/email','DELETE');setRequested(false);notify(t('Pending email-change links canceled.'))}}><Tr>Cancel pending email change</Tr></Action>
  </section></FormValidation>
  <FormValidation><section className="panel form-panel"><h2><Tr>Security</Tr></h2>
   <Field name="current_password" label="Current password"><input type="password" value={current} onChange={e=>setCurrent(e.target.value)} autoComplete="current-password"/></Field>
   <Field name="password" aliases={["password_confirmation"]} label="New password" hint="At least 10 characters; up to 72 bytes. Unicode characters may use more than one byte."><input type="password" value={password} onChange={e=>setPassword(e.target.value)} autoComplete="new-password"/></Field>
   <Action className="button secondary" onClick={async()=>{await api('me/password','POST',{current_password:current,password,password_confirmation:password});setPassword('');setCurrent('');notify(t('Password updated. Other sessions and pending email changes have been revoked.'))}}><Tr>Update password</Tr></Action>
   {boot.user.role==='customer'&&<><hr/><h3><Tr>Google sign-in</Tr></h3>{boot.google_connected?<p><Tr>Your Google account is connected.</Tr></p>:<><p><Tr>Connect the Google account with the same email address to sign in with Google.</Tr></p><a className="button secondary" href={'/auth/google/redirect?link=1&locale='+boot.user.locale}><Tr>Connect Google account</Tr></a></>}</>}<p><Link className="text-button" to={boot.user.role==='customer'?'/forgot-password':'/admin/forgot-password'}><Tr>Set or reset your password</Tr></Link></p>
   <hr/><h3><Tr>Signed-in sessions</Tr></h3><Action className="text-button" onClick={async()=>setSessions(await api('me/sessions'))}><Tr>View active sessions</Tr></Action>
   {sessions&&<ul className="session-list" aria-label={t('Active sessions')}>{sessions.map((session,index)=><li key={index}><strong>{t(session.current?'This session':'Other session')}</strong><p>{session.user_agent||t('Unknown browser')}</p><small>{t('Last active {date}',{date:date(new Date(session.last_activity*1000).toISOString())})}</small></li>)}</ul>}
   <Action className="text-button" onClick={async()=>{await api('me/sessions','DELETE');setSessions(null);notify(t('Other sessions signed out.'))}}><Tr>Sign out other sessions</Tr></Action>
  </section></FormValidation>
  <FormValidation><section className="panel form-panel"><h2><Tr>Email notifications</Tr></h2><p><Tr>Choose which activity emails you receive. Updates remain in your notification inbox. Account verification and security emails are always sent.</Tr></p>
   {Object.entries(emailCategories).map(([key,label])=><label className="preference-option" key={key}><input type="checkbox" checked={preferences[key]} onChange={e=>setPreferences({...preferences,[key]:e.target.checked})}/><span>{t(label)}</span></label>)}
   <Action onClick={async()=>{await api('me/notifications','PATCH',preferences);await refresh();notify(t('Email preferences saved.'))}}><Tr>Save email preferences</Tr></Action>
  </section></FormValidation>
  {boot.user.role==='customer'&&<AccountClosureSettings/>}
 </div></>;
}

export function EmailConfirmation(){
 const {boot,refresh,notify,t}=useApp(),location=useLocation(),navigate=useNavigate();
 const email=new URLSearchParams(location.search).get('email');
 return <><PageHeading title="Confirm your new email" description="Review the address before updating your account."/><FormValidation><section className="panel form-panel">
  {boot.user?<><p><Tr>Change your signed-in account from </Tr><strong>{boot.user.email}</strong><Tr> to </Tr><strong>{email}</strong>?</p><p><Tr>Other sessions will be signed out. This link can be used once.</Tr></p><Action onClick={async()=>{const response=await fetch(location.pathname+location.search,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','X-CSRF-TOKEN':csrfToken(),'X-Requested-With':'XMLHttpRequest'}});const data=await response.json();if(!response.ok)throw Error(data.errors?Object.values(data.errors).flat().join(' '):data.message||'Unable to confirm this email change.');await refresh();navigate('/account',{replace:true});notify(t('Email updated and verified.'))}}><Tr>Confirm email change</Tr></Action></>:<p><Tr>Sign in to the account that requested this change, then open the confirmation link again.</Tr></p>}
  <Link className="text-button" to="/account"><Tr>Return to account settings</Tr></Link>
 </section></FormValidation></>;
}

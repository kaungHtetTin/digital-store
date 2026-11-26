import React from 'react';
import {useApp} from './lib';

export function GuestLanguage(){
 const {boot,t,changeGuestLanguage,languageBusy,notify}=useApp();
 if(boot.user)return null;
 return <label className="language-picker"><span>{t('Language')}</span><select aria-label={t('Guest language')} value={boot.locale??'en'} disabled={languageBusy} aria-busy={languageBusy} onChange={event=>changeGuestLanguage(event.target.value).catch((error:Error)=>notify(error.message,'error'))}><option value="en" lang="en">English</option><option value="my" lang="my">မြန်မာ</option></select></label>;
}

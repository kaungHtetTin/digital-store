import React from 'react';
import {Row,Tr} from './lib';

export function PaymentMethodSummary({method}:{method:Row}){
 if(!method.provider_name&&(!method.type||method.type==='other'))return null;
 const labels:Record<string,string>={mobile_wallet:'Mobile wallet',bank_transfer:'Bank transfer',other:'Other payment method'};
 return <span className="payment-method-summary"><span><Tr>{labels[method.type]??'Other payment method'}</Tr></span>{method.provider_name&&<span>{method.provider_name}</span>}</span>;
}

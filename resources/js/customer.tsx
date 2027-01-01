import {CheckoutQuestions,CheckoutAnswers} from './checkout-fields';
import {appUrl} from './app-url';
import {Withdrawals} from './withdrawals';
import {ProductDescription} from './product-description';
import {Tr} from './lib';
import {UploadProgress} from './upload-progress';
import {PaymentMethodSummary} from './payment-method-summary';
import React,{useEffect,useState} from 'react';
import {Link,useNavigate,useParams,useSearchParams} from 'react-router-dom';
import {Package,Sparkles,Search,SlidersHorizontal,ShieldCheck,Clock,LifeBuoy,Plus,Wallet,ChevronRight,Check,Repeat2,ShoppingBag,UploadCloud,Eye,Download,Copy,LockKeyhole,Mail,User,CheckCircle2,MessageCircle,Palette,BookOpen,Grid2X2,Zap,ArrowUpRight} from 'lucide-react';
import {WalletHistory} from './history';
import {ContextChatLink} from './chat';
import {Pagination} from './operations';
import {FormValidation,Action,ApiError,api,Badge,date,Empty,Field,mmk,Modal,Row,uid,useApp} from './lib';

const productBrands:[RegExp,string,string][]=[
 [/\bcap[\s-]*cut\b/i,'capcut','#5159cd'],
 [/\bchat[\s-]*gpt\b/i,'chatgpt','#087d73'],
 [/\bduolingo\b/i,'duolingo','#418421'],
 [/\bspotify\b/i,'spotify','#147448'],
 [/\bnord[\s-]*vpn\b/i,'nordvpn','#2465bc'],
 [/\bcanva\b/i,'canva','#1678aa'],
 [/\bwink\b/i,'wink','#ac4279'],
 [/\bgemini\b/i,'gemini','#3462bc'],
 [/\bclaude\b/i,'claude','#bc5742'],
 [/\bnotion\b/i,'notion','#475569'],
 [/\bgrammarly\b/i,'grammarly','#087d73'],
];

function productArt(product:Row){
 if(product.image_url)return {src:product.image_url,tone:product.color};
 const identity=[product.brand,product.name,product.slug].join(' ');
 const match=productBrands.find(([pattern])=>pattern.test(identity));
 const chatPlan=product.category==='AI service'&&/^(go|plus)$/i.test(product.brand);
 const logo=match?.[1]??(chatPlan?'chatgpt':null);
 return {src:logo?appUrl('brands/'+logo+'.png'):null,tone:match?.[2]??(chatPlan?'#087d73':'#5159cd')};
}

export function ProductIcon({product,large=false}:{product:Row,large?:boolean}){
 const {src,tone}=productArt(product);
 return <span aria-hidden="true" className={'product-icon '+(large?'large':'')} style={{'--product-color':tone} as React.CSSProperties}>
  {src?<img src={src} alt=""/>:<span>{(product.brand||product.name||'?').slice(0,2).toUpperCase()}</span>}
 </span>;
}
export function PageHeading({eyebrow,title,description,action}:{eyebrow?:string,title:string,description:string,action?:React.ReactNode}){const {t}=useApp();return <div className="page-heading"><div>{eyebrow&&<span className="eyebrow">{t(eyebrow)}</span>}<h1>{t(title)}</h1><p>{t(description)}</p></div>{action}</div>}
function StockCount({stock}:{stock:number|null}){
 const {t}=useApp();
 const status=stock==null?'unknown':stock>0?'available':'empty';
 return <span className="stock-count" data-status={status}>
  <Package size={14} aria-hidden="true"/>
  {stock==null?t('Check availability'):stock>0?t('{count} in stock',{count:stock.toLocaleString('en-US')}):t('Out of stock')}
 </span>;
}

function ProductCardArt({product}:{product:Row}){
 const {src,tone}=productArt(product);
 return <div className="product-card-art" style={{'--tone':tone} as React.CSSProperties}>
  {src?<img className={product.image_url?'product-upload':'brand-logo'} src={src} alt=""/>:<strong aria-hidden="true">{(product.brand||product.name||'?').slice(0,2).toUpperCase()}</strong>}
 </div>;
}

export function Store(){
 const {boot,t}=useApp(),[params,setParams]=useSearchParams();
 const search=params.get('q')??'',category=params.get('category')??'All products',brand=params.get('brand')??'',minimum=params.get('min')??'',maximum=params.get('max')??'';
 const availability=['available','unavailable','unknown'].includes(params.get('availability')??'')?params.get('availability')!:'',sort=['name','low','high'].includes(params.get('sort')??'')?params.get('sort')!:'featured';
 const setFilter=(key:string,value:string)=>setParams(previous=>{const next=new URLSearchParams(previous);if(value&&!(key==='category'&&value==='All products')&&!(key==='sort'&&value==='featured'))next.set(key,value);else next.delete(key);return next},{replace:true});
 const resetFilters=()=>setParams(previous=>{const next=new URLSearchParams(previous);for(const key of ['q','category','brand','availability','min','max','sort'])next.delete(key);return next},{replace:true});
 const validPrice=(value:string)=>value===''||(/^\d+$/.test(value)&&Number.isSafeInteger(Number(value)));
 const priceError=!validPrice(minimum)||!validPrice(maximum)?'Enter whole MMK amounts of zero or more.':minimum!==''&&maximum!==''&&Number(minimum)>Number(maximum)?'Minimum price must not exceed maximum price.':'';
 const brands=[...new Set<string>(boot.products.map((p:Row)=>p.brand).filter(Boolean))].sort((a,b)=>a.localeCompare(b));
 const categoryLabel=(name:string)=>name==='All products'?t(name):(boot.categories.find((item:Row)=>item.name===name)?.label??name);
 const categories=['All products',...new Set<string>([...boot.categories.map((c:Row)=>c.name),...boot.products.map((p:Row)=>p.category)])];
 const icons=[Grid2X2,Sparkles,Palette,BookOpen];
 const activeFilters=[brand,availability,minimum,maximum].filter(Boolean).length;
 const [filtersOpen,setFiltersOpen]=useState(activeFilters>0);
 useEffect(()=>{if(priceError)setFiltersOpen(true)},[priceError]);
 const products=boot.products.filter((p:Row)=>{
  const price=p.retail_summary.price,stock=p.stock===null||p.stock===undefined?'unknown':p.stock>0?'available':'unavailable';
  return !priceError&&(category==='All products'||p.category===category)&&(!brand||p.brand===brand)&&(!availability||stock===availability)&&`${p.name} ${p.brand} ${p.description}`.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase())&&(minimum===''||(price!==null&&price>=Number(minimum)))&&(maximum===''||(price!==null&&price<=Number(maximum)));
 }).sort((a:Row,b:Row)=>{
  const names=()=>a.name.localeCompare(b.name)||a.id-b.id;
  if(sort==='name')return names();
  if(sort==='low'||sort==='high')return (a.retail_summary.price===null?(b.retail_summary.price===null?0:1):b.retail_summary.price===null?-1:(sort==='low'?a.retail_summary.price-b.retail_summary.price:b.retail_summary.price-a.retail_summary.price))||names();
  return Number(b.featured)-Number(a.featured);
 });
 return <>
 <section className="store-cover">
  <div className="cover-copy">
   <span><Sparkles size={15}/>{boot.store.name}</span>
   <h1>{t('Premium apps, ')}<em>{t('local prices.')}</em></h1>
   <p>{t('Choose a plan and pay in MMK with your wallet.')}</p>
  </div>
  <div className="cover-art" aria-hidden="true">
   <svg viewBox="0 0 540 240" preserveAspectRatio="none">
    {Array.from({length:26},(_,i)=><path key={i} d={`M0 ${210+i*3} C210 ${280-i*7} 240 ${-90+i*13} 550 ${60-i*4}`} fill="none" stroke="currentColor" strokeWidth=".9"/>)}
   </svg>
   {['canva','chatgpt','capcut','spotify'].map(name=><img alt="" key={name} src={appUrl('brands/'+name+'.png')}/>)}
  </div>
 </section>
 <section id="catalog" className="catalog">
  <div className="shop-tools">
   <h2>{t('Find your next essential')}</h2>
   <div className="catalog-search"><Search size={18}/><input aria-label={t('Search products')} placeholder={t('Search tools…')} value={search} onChange={e=>setFilter('q',e.target.value)}/></div>
   <button className="filter-toggle" aria-expanded={filtersOpen} aria-controls="shop-filters" onClick={()=>setFiltersOpen(!filtersOpen)}>
    <SlidersHorizontal size={17}/>{t('Filters')}{activeFilters>0&&<b>{activeFilters}</b>}
   </button>
  </div>
  <div id="shop-filters" hidden={!filtersOpen}>
  <div className="catalog-filters" role="group" aria-label={t('Filter products')}>
  <label><Tr>Brand / service</Tr><select aria-label={t('Brand / service')} value={brand} onChange={e=>setFilter('brand',e.target.value)}><option value="">{t('All brands')}</option>{brands.map(name=><option key={name} value={name}>{name}</option>)}</select></label>
  <label><Tr>Availability</Tr><select aria-label={t('Availability')} value={availability} onChange={e=>setFilter('availability',e.target.value)}><option value="">{t('All availability')}</option><option value="available">{t('Available')}</option><option value="unavailable">{t('Currently unavailable')}</option><option value="unknown">{t('Check availability')}</option></select></label>
  <label><Tr>Minimum price (MMK)</Tr><input type="text" inputMode="numeric" value={minimum} aria-invalid={!!priceError} aria-describedby="catalog-price-help" onChange={e=>setFilter('min',e.target.value)}/></label>
  <label><Tr>Maximum price (MMK)</Tr><input type="text" inputMode="numeric" value={maximum} aria-invalid={!!priceError} aria-describedby="catalog-price-help" onChange={e=>setFilter('max',e.target.value)}/></label>
  <button className="button secondary small" onClick={resetFilters}><Tr>Reset filters</Tr></button>
 </div><p id="catalog-price-help" className={priceError?'catalog-price-help form-error':'catalog-price-help'} role={priceError?'alert':undefined}>{t(priceError||'Price filters use the displayed starting price for products with multiple durations.')}</p>
 </div>
 <div className="shop-browse"><div className="category-tabs">{categories.map((c,i)=>{const Icon=icons[i]??Grid2X2;return <button key={c} className={category===c?'active':''} aria-pressed={category===c} onClick={()=>setFilter('category',c)}><Icon size={16}/>{categoryLabel(c)}</button>})}</div> <div className="results-row"><span role="status">{products.length}<Tr> products to explore</Tr></span><label><Tr>Sort by </Tr><select aria-label={t('Sort products')} value={sort} onChange={e=>setFilter('sort',e.target.value)}><option value="featured"><Tr>Recommended</Tr></option><option value="name"><Tr>Name: A to Z</Tr></option><option value="low"><Tr>Price: low to high</Tr></option><option value="high"><Tr>Price: high to low</Tr></option></select></label></div></div><div className="product-grid">{products.map((p:Row)=><Link className="product-card" key={p.id} to={'/products/'+p.slug}><ProductCardArt product={p}/><h3>{p.name}</h3><StockCount stock={p.stock}/><div className="product-card-bottom"><div><small>{p.retail_summary.original_price?<span className="sale-line"><del>{new Intl.NumberFormat().format(p.retail_summary.original_price)}</del><b className="sale-percent">−{p.discount_percent}%</b></span>:p.retail_summary.uses_variants?<Tr>{'Starting from'}</Tr>:<Tr>{'Retail price'}</Tr>}</small><strong>{p.retail_summary.price===null?<Tr>{'Price unavailable'}</Tr>:new Intl.NumberFormat().format(p.retail_summary.price)} {p.retail_summary.price!==null&&<span><Tr>MMK</Tr></span>}</strong></div><span className="card-open"><Plus size={20}/></span></div></Link>)}</div>{products.length===0&&<Empty title="No matching tools" text="Try another search or reset your filters."/>}</section>
 <section className="help-banner"><span className="help-banner-icon"><LifeBuoy size={27}/></span><div><h3><Tr>Help center</Tr></h3><p><Tr>We’re just a message away.</Tr></p></div><Link className="button secondary" to="/chat"><Tr>Chat with support</Tr><ArrowUpRight size={17}/></Link></section></>
}
export function ProductPage(){
 const {slug}=useParams(),{boot,refresh,notify,t}=useApp(),navigate=useNavigate();const product=boot.products.find((p:Row)=>p.slug===slug);
 const [paying,setPaying]=useState(false);
 const [answers,setAnswers]=useState<Row>({});
 const [quantity,setQuantity]=useState(1),[email,setEmail]=useState(''),[accounts,setAccounts]=useState(''),[activationIdentifier,setActivationIdentifier]=useState(''),[months,setMonths]=useState(1),[quote,setQuote]=useState<Row|null>(null),[subscribe,setSubscribe]=useState(false),[consent,setConsent]=useState(false),[termsAccepted,setTermsAccepted]=useState(false),[subscriptionKey,setSubscriptionKey]=useState(uid());
 useEffect(()=>{setMonths(product?.requirements?.allowedMonths?.find((value:number)=>product?.duration_prices?.[String(value)])??1);setQuantity(product?.requirements?.quantityFixed??product?.requirements?.minQuantity??1);setAnswers({});setEmail('');setAccounts('');setTermsAccepted(false);setActivationIdentifier('');setQuote(null);setSubscribe(false);setConsent(false);setSubscriptionKey(uid())},[slug,product?.requirements?.purchaseTerms]);
 const currentPrice=product?.requirements?.slotMonths?(product.sale_duration_prices??product.duration_prices)?.[String(months)]:product?.retail_summary.price;
 useEffect(()=>{setConsent(false)},[currentPrice]);
 useEffect(()=>{
  if(!quote||paying||!quote.shortWindow)return;
  const timer=window.setTimeout(()=>{
   setQuote(null);setConsent(false);notify('The price changed. Please review the new total.');refresh().catch(()=>{});
  },Math.max(0,quote.deadline-Date.now()));
  return ()=>window.clearTimeout(timer);
 },[quote,paying]);
 if(!product)return <Empty title="Product not found"/>;
 const selectedDuration=product.requirements?.slotMonths?months+' months':product.duration;
 const regularPrice=product.requirements?.slotMonths?product.duration_prices?.[String(months)]:product.price;
 const unitPrice=currentPrice??null;
 const fixed=product.requirements?.quantityFixed??(product.type==='slot'?1:null);
 const minimum=fixed??product.requirements?.minQuantity??1;
 const safeQuantity=regularPrice>0?Math.floor(Number.MAX_SAFE_INTEGER/regularPrice):Infinity;
 const limit=Math.min(fixed??product.requirements?.maxQuantity??100,safeQuantity);
 const maximum=Math.min(limit,product.stock??limit);
 const unavailable=maximum<minimum;
 const invalidQuantity=!Number.isInteger(quantity)||quantity<minimum||quantity>maximum;
 const inputs={...answers,product_id:product.id,quantity,...(product.requirements?.purchaseTerms?{accept_purchase_terms:termsAccepted}:{}),...(product.requirements?.activationIdentifier?{activation_identifier:activationIdentifier}:{}),customer_email:email,customer_accounts:accounts.split('\n').map(s=>s.trim()).filter(Boolean),slot_months:months};
 const reviewSubscription=subscribe&&(product.checkout_fields||product.type==='slot'||product.type==='upgrade_account'||product.requirements?.customerEmail||product.requirements?.activationIdentifier);
 const activate=async(payload:Row)=>{
  await api('subscriptions','POST',payload);
  await refresh();notify('Subscription purchase submitted. Activation follows supplier fulfillment.');navigate('/subscriptions');
 };
 const start=async()=>{
  if(!boot.user){navigate('/login');return}
  try{
   if(subscribe&&!consent)throw new Error('Please accept the recurring wallet billing terms.');
   const subscription=subscribe?{...inputs,consent:true,authorized_amount:unitPrice,client_key:subscriptionKey}:null;
   if(subscription&&!reviewSubscription)return await activate(subscription);
   const result=await api('checkout/quotes','POST',inputs);
   if(subscription&&result.total!==unitPrice){
    setConsent(false);await refresh();notify('The price changed. Please review the new total.');return;
   }
   setQuote({...result,subscription,shortWindow:result.expires_in<120,deadline:Date.now()+result.expires_in*1000});
  }catch(error){if(error instanceof ApiError&&(error.errors.product||error.errors.quantity))await refresh().catch(()=>{});throw error}
 };
 const editAnswer=(key:string)=>{
  setQuote(null);
  requestAnimationFrame(()=>{
   const field=document.querySelector<HTMLElement>('.checkout-panel [name="'+CSS.escape(key)+'"]');
   field?.focus({preventScroll:true});
   field?.scrollIntoView({block:'center',behavior:'instant'});
  });
 };
 const confirm=async()=>{
  if(!quote||paying)return;
  setPaying(true);
  try{
   if(quote.subscription)return await activate(quote.subscription);
   const order=await api('orders','POST',{quote_id:quote.id,client_key:uid()});
   await refresh();navigate('/orders/'+order.id);notify('Order submitted. Track your delivery here.');
  }catch(error){
   if(error instanceof ApiError&&(error.errors.product||error.errors.quantity)){setQuote(null);await refresh().catch(()=>{})}
   throw error;
  }finally{setPaying(false)}
 };
 return <><Link to="/" className="back-link"><Tr>Discover / </Tr>{product.category_label??product.category}</Link><div className="product-detail"><section className="panel product-story"><div className={product.image_url?"product-visual uploaded-visual":"product-visual"} style={{'--product-color':productArt(product).tone} as React.CSSProperties}><ProductIcon product={product} large/><div className="visual-orbit"/></div><span className="eyebrow">{product.category_label??product.category}</span><h1>{product.name}</h1><ProductDescription text={product.description}/><div className="feature-list"><span><CheckCircle2/> {selectedDuration}<Tr> of premium access</Tr></span><span><ShieldCheck/><Tr> Secure purchase with your MMK wallet</Tr></span><span><LifeBuoy/><Tr> Dedicated customer support</Tr></span></div><div className="info-box"><Clock size={20}/><div><strong>{t(product.type==='account'?'Account delivery':'Supplier fulfillment')}</strong><p>{t(product.type==='account'?'View account details securely in your order when delivery is confirmed.':'Your request may require supplier processing. Track progress from your orders.')}</p></div></div></section><FormValidation><section className="panel checkout-panel"><span className="eyebrow"><Tr>MAKE IT YOURS</Tr></span><h2><Tr>Your digital upgrade</Tr></h2>{unitPrice!==null&&regularPrice>unitPrice&&<div className="sale-line"><del>{mmk(regularPrice)}</del><b className="sale-percent">−{product.discount_percent}%</b></div>}<div className="price-display">{unitPrice===null?t('Price unavailable'):mmk(unitPrice)}<small><Tr>/ </Tr>{selectedDuration}</small></div>
 <div className="checkout-stock">
  <StockCount stock={product.stock}/>
  {unavailable&&maximum>0?<small className="field-error">{t('Minimum order: {count}',{count:minimum})}</small>
   :!subscribe&&!unavailable&&(product.stock==null||limit<product.stock)&&<small>{t('Max per order: {count}',{count:limit})}</small>}
 </div>
 <hr/>
 {product.type!=='slot'&&<Field name="quantity" label="Quantity" hint={subscribe?'Monthly subscriptions cover one unit.':undefined}
  error={!unavailable&&invalidQuantity?t('Choose a whole number from {min} to {max}.',{min:minimum,max:maximum}):undefined}>
  <input disabled={subscribe||fixed!=null||unavailable} type="number" inputMode="numeric" min={minimum} max={maximum}
   value={quantity||''} onChange={e=>setQuantity(Number(e.target.value))}/>
 </Field>}
 <CheckoutQuestions product={product} answers={answers} change={setAnswers}/>{(product.type==='slot'||product.requirements?.customerEmail)&&<Field name="customer_email" label="Invitation email"><input type="email" placeholder="you@example.com" value={email} onChange={e=>setEmail(e.target.value)}/></Field>}{product.requirements?.activationIdentifier&&<Field name="activation_identifier" label="Activation identifier" hint="Enter the email, Telegram ID or service identifier requested in the product description. Do not include passwords."><input maxLength={500} value={activationIdentifier} onChange={e=>setActivationIdentifier(e.target.value)}/></Field>}{product.type==='upgrade_account'&&<Field name="customer_accounts" label="Account identifiers" hint="One unique account identifier per unit, on separate lines. Do not include passwords."><textarea value={accounts} onChange={e=>setAccounts(e.target.value)}/></Field>}{product.requirements?.slotMonths&&<Field name="slot_months" label="Duration"><select value={months} onChange={e=>{setMonths(Number(e.target.value));if(Number(e.target.value)!==1){setSubscribe(false);setConsent(false)}}}>{product.requirements.allowedMonths.map((m:number)=><option key={m} value={m} disabled={!product.duration_prices?.[String(m)]}>{m}<Tr> months</Tr></option>)}</select></Field>}{product.requirements?.activationUrl&&<p><a className="text-button" href={product.requirements.activationUrl} target="_blank" rel="noopener noreferrer"><Tr>Activation website</Tr></a></p>}{product.requirements?.purchaseTerms&&<div className="supplier-purchase-terms"><h3><Tr>Product purchase and activation terms</Tr></h3><p style={{whiteSpace:'pre-wrap',overflowWrap:'anywhere'}}>{product.requirements.purchaseTerms}</p><Field name="accept_purchase_terms" label="Accept product terms"><span className="check-label"><input type="checkbox" checked={termsAccepted} onChange={e=>setTermsAccepted(e.target.checked)}/><span><Tr>I accept the purchase and activation terms above.</Tr></span></span></Field></div>}{product.subscribable&&<div className="subscription-choice"><label className="check-label"><input type="checkbox" disabled={!!product.requirements?.slotMonths&&months!==1} checked={subscribe} onChange={e=>{setSubscribe(e.target.checked);setQuantity(e.target.checked?1:minimum)}}/><span><strong><Tr>Keep the possibilities going</Tr></strong><small><Tr>Automatically renew every month from your wallet.</Tr></small></span><Repeat2 size={20}/></label>{subscribe&&<><p><Tr>Renewal method: </Tr>{t(({same_service:'verified same-service extension',replacement:'replacement access may be delivered',invitation:'repeat invitation or supplier processing'} as Record<string,string>)[product.renewal_method]??'Not verified')}<Tr>. Price increases require your confirmation. Cancel future renewal anytime.</Tr></p><label className="check-label"><input type="checkbox" checked={consent} onChange={e=>setConsent(e.target.checked)}/><Tr>I authorize monthly wallet deductions of up to </Tr>{unitPrice===null?t('Not configured'):mmk(unitPrice)}<Tr> under the </Tr><Link to="/terms"><Tr>terms</Tr></Link><Tr>.</Tr></label></>}</div>}<div className="summary-line"><span><Tr>Total</Tr></span><strong>{unitPrice===null?t('Not configured'):unavailable||invalidQuantity?'—':mmk(unitPrice*quantity)}</strong></div>{boot.user&&<div className="balance-preview"><Wallet size={17}/><Tr> Available: </Tr>{mmk(boot.user.balance-boot.user.reserved)}</div>}<Action className="button full" disabled={!!boot.store.financial_maintenance||unavailable||invalidQuantity||unitPrice===null||(subscribe&&months!==1)} onClick={start}><ShoppingBag size={18}/>{t(subscribe&&!reviewSubscription?'Activate monthly subscription':'Continue to checkout')}</Action><p className="secure-caption"><LockKeyhole size={13}/><Tr> Secure wallet payment · MMK</Tr></p></section></FormValidation></div>{quote&&<Modal title="Confirm your purchase" onClose={()=>{if(!paying)setQuote(null)}}><div className="modal-body"><ProductIcon product={product}/><h3>{quote.product_name}</h3><div className="summary-line"><span><Tr>Quantity</Tr></span><strong>{quote.quantity}</strong></div><div className="summary-line"><span><Tr>Duration</Tr></span><strong>{quote.duration}</strong></div>
 <CheckoutAnswers data={quote.checkout_details} title="Review your details" onEdit={editAnswer} disabled={paying}/>
 {quote.discount_mmk>0&&<><div className="summary-line"><span><Tr>Original total</Tr></span><del>{mmk(quote.total+quote.discount_mmk)}</del></div><div className="summary-line"><span><Tr>Discount</Tr></span><strong className="sale-percent">−{mmk(quote.discount_mmk)}</strong></div></>}
 <div className="summary-line"><span><Tr>Wallet payment</Tr></span><strong>{mmk(quote.total)}</strong></div>
 {quote.subscription&&<p><Tr>Automatically renew every month from your wallet.</Tr></p>}
 {quote.shortWindow?<p><Tr>The price changes soon. Review the new total if this quote expires.</Tr></p>:!quote.subscription&&<p><Tr>This quote expires in two minutes. Your order will continue processing if you close this page.</Tr></p>}
 <Action className="button full" disabled={paying||!!boot.store.financial_maintenance} onClick={confirm}>{quote.subscription?<Tr>Activate monthly subscription</Tr>:<><Tr>Confirm and pay </Tr>{mmk(quote.total)}</>}</Action></div></Modal>}</>
}
export function WalletPage(){
 const [upload,setUpload]=useState<number|null|undefined>(undefined);
 const {boot,account,refresh,notify,t}=useApp(),[show,setShow]=useState(false),[tab,setTab]=useState('transactions'),[method,setMethod]=useState(String(boot.payment_methods[0]?.id ?? '')),[amount,setAmount]=useState('50000'),[file,setFile]=useState<File|null>(null),[reference,setReference]=useState(''),[payer,setPayer]=useState(boot.user.name),[time,setTime]=useState(''),[topupKey,setTopupKey]=useState(uid());
 const selected=boot.payment_methods.find((m:Row)=>String(m.id)===method),user=account.user ?? boot.user;
 return <><Withdrawals key={boot.user.id} renderHeader={withdrawButton=><><PageHeading eyebrow="YOUR MONEY, SIMPLIFIED" title="A wallet of possibilities" description="Top up once. Make room for everything you want to do." action={<div className="wallet-actions">{withdrawButton}<button className="button" disabled={!!boot.store.financial_maintenance} onClick={()=>setShow(true)}><Plus size={18}/><Tr>Top up wallet</Tr></button></div>}/><div className="wallet-cards"><section className="wallet-card"><span><Wallet size={20}/><span className="wallet-brand"><Tr values={{store:boot.store.name}}>{'{store} wallet'}</Tr></span></span><small><Tr>Available to spend</Tr></small><strong>{mmk(user.balance-user.reserved)}</strong><div><span><Tr>Prepaid balance</Tr></span><ShieldCheck size={19}/></div></section><section className="panel wallet-stat"><span className="stat-icon"><Clock/></span><small><Tr>Reserved funds</Tr></small><h2>{mmk(user.reserved)}</h2><p><Tr>Held for pending purchases and withdrawals.</Tr></p></section><section className="panel wallet-stat"><span className="stat-icon green"><CheckCircle2/></span><small><Tr>Total wallet funds</Tr></small><h2>{mmk(user.balance)}</h2><p><Tr>Includes your available and reserved balance.</Tr></p></section></div></>}/><WalletHistory preferredType={tab==='topups'?'topups':undefined}/>{show&&<Modal title="Top up your wallet" onClose={()=>setShow(false)}><div className="modal-body"><div className="steps"><span className="active"><Tr>1. Transfer</Tr></span><span><Tr>2. Submit proof</Tr></span><span><Tr>3. Get approved</Tr></span></div><fieldset className="upload-fields" disabled={upload!==undefined}><Field name="payment_method_id" label="Payment method"><select value={method} onChange={e=>setMethod(e.target.value)}>{boot.payment_methods.map((m:Row)=><option key={m.id} value={m.id}>{m.name}</option>)}</select></Field>{selected&&<div className="payment-destination"><strong>{selected.name}</strong><PaymentMethodSummary method={selected}/><span>{selected.holder}</span><b>{selected.account}</b>{selected.qr_url&&<img src={selected.qr_url} className="payment-qr" alt={t('Payment QR code')}/>}<p>{selected.instructions}</p><small><Tr>Limits: </Tr>{mmk(selected.minimum)}<Tr> – </Tr>{mmk(selected.maximum)}</small></div>}<div className="form-grid"><Field name="amount" label="Amount (MMK)"><input type="number" min="1" value={amount} onChange={e=>setAmount(e.target.value)}/></Field><Field name="payer" label="Payer name"><input value={payer} onChange={e=>setPayer(e.target.value)}/></Field></div><Field name="transfer_reference" label="Transfer reference" hint="Optional"><input value={reference} onChange={e=>setReference(e.target.value)} placeholder="Payment transaction ID"/></Field><Field name="transferred_at" label="Transfer date and time" hint="Optional"><input type="datetime-local" value={time} onChange={e=>setTime(e.target.value)}/></Field><div className="upload-zone"><UploadCloud/><Field name="proof" label="Upload your payment screenshot" hint="JPEG, PNG or WebP · up to 5 MB"><input type="file" accept="image/jpeg,image/png,image/webp" onChange={e=>setFile(e.target.files?.[0]??null)}/></Field>{file&&<strong>{file.name}</strong>}</div><div className="info-box"><Clock size={18}/><p><Tr>Our team verifies each transfer manually. Your balance updates after approval.</Tr></p></div></fieldset><UploadProgress value={upload}/><Action disabled={upload!==undefined||!!boot.store.financial_maintenance} className="button full" onClick={async()=>{if(!file)throw new ApiError('Add your payment screenshot.',422,{proof:['Add your payment screenshot.']});const f=new FormData();Object.entries({payment_method_id:method,amount,transfer_reference:reference,payer,transferred_at:time?new Date(time).toISOString():'',client_key:topupKey}).forEach(([k,v])=>f.append(k,v));f.append('proof',file);let result;try{result=await api('topups','POST',f,{onUploadProgress:setUpload});if(!Number.isSafeInteger(result.id)||result.id<1)throw new Error('The server did not confirm the top-up. Retry the same request or check its history.')}finally{setUpload(undefined)}setTopupKey(uid());setShow(false);setTab('topups');notify(t('Top-up submitted for manual review.'));try{await refresh()}catch{throw new Error(t('Top-up submitted, but history could not refresh. Reconnect to review it.'))}}}><Tr>Submit top-up request</Tr></Action></div></Modal>}</>
}
export {Subscriptions} from './subscriptions';
export {Profile} from './profile';
export function InfoPage({kind='help'}:{kind?:string}){const {boot}=useApp();return <><PageHeading title={kind==='terms'?'Terms & refund policy':kind==='privacy'?'Your privacy matters':'A little help, whenever you need it'} description="Clear answers for a smoother digital experience."/><section className="panel prose">{kind==='help'?<><h2 className="store-brand-text"><Tr values={{store:boot.store.name}}>{'How {store} works'}</Tr></h2><h3><Tr>1. Add funds to your wallet</Tr></h3><p><Tr>Choose a payment method, transfer your amount, and upload your proof. Our team manually verifies the receipt before adding funds.</Tr></p><h3><Tr>2. Find your digital essential</Tr></h3><p><Tr>Browse services, check their requirements and confirm your MMK wallet purchase. Delivery details are available in your order.</Tr></p><h3><Tr>3. Keep your favorites going</Tr></h3><p><Tr>Eligible monthly subscriptions renew from available wallet funds with your consent. If your balance is low, top up to resume eligible renewal.</Tr></p>{boot.store.help_content&&<div className="store-help-content"><h3><Tr>More information</Tr></h3><p>{boot.store.help_content}</p></div>}<h3><Tr>Talk to a real person</Tr></h3>{boot.store.support_contact&&<p className="support-contact">{boot.store.support_contact}</p>}<p>{boot.store.support_hours}<Tr>. Leave a message any time; replies follow our support hours.</Tr></p><Link to="/chat" className="button"><Tr>Open support chat</Tr></Link></>:<p>{boot.store[kind]}</p>}</section></>}

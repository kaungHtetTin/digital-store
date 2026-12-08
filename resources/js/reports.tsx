import {appUrl} from './app-url';
import {TableScroll} from './table-scroll';
import React,{useEffect,useState} from 'react';
import {useLocation,useSearchParams} from 'react-router-dom';
import {RefreshCw,ShieldCheck,TriangleAlert,Wallet,ChartNoAxesCombined,TrendingUp,ReceiptText} from 'lucide-react';
import {Action,api,date,Empty,Loading,mmk,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';
import {useQueryResource} from './query-resource';
import {queryString,ReportFilters} from './report-filters';

export function Reports(){
 const [params,setParams]=useSearchParams(),[checks,setChecks]=useState<Row|null>(null);
 const applied=Object.fromEntries(params),query=params.toString();
 const {hash}=useLocation();
 const {data:report,error,loading:busy,reload:load}=useQueryResource('admin/reports?'+query);
 useEffect(()=>{if(hash==='#metric-definitions'){const target=document.getElementById('metric-definitions');target?.focus();target?.scrollIntoView({block:'start'})}},[hash,report]);
 return <><PageHeading eyebrow="MAKE THE NUMBERS MEANINGFUL" title="Financial reports" description="Receipts, recognized sales, supplier costs and refunds, with a clear MMK trail."/>
 <section className="panel"><ReportFilters applied={applied} onApply={filters=>setParams(queryString(filters))} busy={busy} exportUrl={report?appUrl('api/v1/admin/reports/export?'+queryString(report.filters)):undefined}/>{error?<div className="empty" role="alert"><h3><Tr>Couldn’t load the report</Tr></h3><p><Tr>{error}</Tr></p><Action onClick={load}><Tr>Try again</Tr></Action></div>:!report?<Loading/>:<>
 <div className="report-meta"><span>{report.filters.from} – {report.filters.to} · {report.timezone}</span><span><Tr>Generated </Tr>{date(report.generated_at)}</span></div>
 <div className="admin-stats report-metrics">{[[Wallet,'Approved receipts',report.totals.receipts],[ChartNoAxesCombined,'Net recognized sales',report.totals.net_sales],[ReceiptText,'Recorded supplier cost',report.totals.cost],[TrendingUp,'Gross profit',report.totals.gross_profit]].map(([Icon,label,value]:any)=><div className="metric" key={label}><div><span className="stat-icon"><Icon size={20}/></span><small><Tr>{label}</Tr></small></div><h2>{mmk(value)}</h2></div>)}</div>
 {report.totals.unvalued_orders>0&&<div className="info-box warning"><TriangleAlert size={18}/><p>{report.totals.unvalued_orders}<Tr> paid orders have no valued supplier cost. Gross profit is incomplete until those costs are reconciled.</Tr></p></div>}
 {report.totals.estimated_orders>0&&<div className="info-box warning"><TriangleAlert size={18}/><p>{report.totals.estimated_orders}<Tr> orders with financial activity in this range still use estimated MMK cost valuations. Review the conversion evidence before financial sign-off.</Tr></p></div>}
 <TableScroll label={'Financial report'}><table><thead><tr><th><Tr>Business date</Tr></th><th className="numeric"><Tr>Net sales</Tr></th><th className="numeric"><Tr>Supplier cost</Tr></th><th className="numeric"><Tr>Gross profit</Tr></th><th className="numeric"><Tr>Fulfillment losses</Tr></th><th className="numeric"><Tr>After losses</Tr></th></tr></thead><tbody>{report.daily.map((day:Row)=><tr key={day.date}><td>{day.date}</td><td className="numeric">{mmk(day.net_sales)}</td><td className="numeric">{mmk(day.cost)}</td><td className="numeric">{mmk(day.gross_profit)}</td><td className="numeric">{mmk(day.fulfillment_losses)}</td><td className="numeric">{mmk(day.net_after_fulfillment_losses)}</td></tr>)}</tbody></table>{!report.daily.length&&<Empty title="No financial activity in this range" text="Choose another date range to review posted transactions."/>}</TableScroll>
 <div className="report-notes"><p><Tr>Fulfillment losses: </Tr><strong>{mmk(report.totals.fulfillment_losses)}</strong><Tr>. After fulfillment losses: </Tr><strong>{mmk(report.totals.net_after_fulfillment_losses)}</strong><Tr>. Supplier reimbursements reverse deferred cost, cost of goods or fulfillment loss on their posting date.</Tr></p><p><Tr>Approved top-ups are receipts and customer liabilities. Net sales include recognized sales returns; refunds of unfulfilled orders reduce deferred sales. Gross profit excludes operating expenses and taxes.</Tr></p><p><Tr>Current wallet liabilities: </Tr><strong>{mmk(report.current.wallet_liability)}</strong><Tr> · Reserved: </Tr><strong>{mmk(report.current.reserved)}</strong><Tr>. These are current balances, independent of the report date range.</Tr></p></div></>}
 </section><section className="panel reconciliation-panel"><div className="panel-heading"><div><h2><Tr>Reconciliation checks</Tr></h2><p><Tr>Find records that need investigation before financial sign-off.</Tr></p></div><Action className="button secondary" onClick={async()=>setChecks(await api('admin/reconciliation'))}><ShieldCheck size={17}/><Tr>Run checks</Tr></Action></div>{checks?<div className="reconciliation-results"><small>{checks.scope} · {date(checks.checked_at)}</small>{Object.entries(checks).filter(([key,value])=>value&&typeof value==='object').map(([key,value]:any)=><div className="reconciliation-item" key={key}><strong className="capitalize">{key.replaceAll('_',' ')} <span className={'badge '+(value.count?'review_required':'active')}>{value.count}</span></strong>{value.items.length>0&&<ul>{value.items.map((row:Row)=><li key={row.id??row.journal_id}>{row.reference??row.name??'Journal #'+row.journal_id} {row.error&&<small>{row.error}</small>}</li>)}</ul>}</div>)}</div>:<div className="report-notes"><p><Tr>Checks compare current wallet caches and ledger balances, journal balancing, approved top-up credits, supplier cost valuation and unresolved orders. External provider charges need independent supplier evidence.</Tr></p></div>}</section>
 <MetricDefinitions/>
 </>
}

function MetricDefinitions(){
 const definitions=[
 ['Approved receipts','Top-up credits posted in the selected period increase wallet liabilities. They are not sales.'],
 ['Completed sales','Revenue is recognized after fulfilled delivery, using the journal posting date.'],
 ['Net recognized sales','Recognized sales less posted sales returns in the selected period.'],
 ['Wallet refunds','Credits returned to wallets in the selected period. Refunds of unfulfilled orders reduce deferred sales.'],
 ['Recorded supplier cost','Posted cost of goods for the selected period. Confirmed and estimated valuations can coexist.'],
 ['Gross profit','Net recognized sales less recorded cost of goods. Missing costs can overstate profit. Operating expenses, taxes and fulfillment losses are excluded.'],
 ['Estimated gross margin','Gross profit divided by positive net recognized sales, multiplied by 100. Unavailable when net sales are zero or negative.'],
 ['Current balances and queues','Wallet liabilities, reserved funds, customer counts, pending top-ups and order backlogs are current and independent of the selected dates.']
 ];
 return <section className="panel metric-definitions"><h2 id="metric-definitions" tabIndex={-1}><Tr>Metric definitions</Tr></h2><dl>{definitions.map(([label,description])=><div key={label}><dt><Tr>{label}</Tr></dt><dd><Tr>{description}</Tr></dd></div>)}</dl></section>
}

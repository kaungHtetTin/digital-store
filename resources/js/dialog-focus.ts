import {RefObject,useLayoutEffect,useRef} from 'react';

const dialogs:HTMLElement[]=[];
const isolated=new Map<HTMLElement,{count:number,original:boolean}>();
let originalOverflow='';
const refreshIsolation=()=>{const active=dialogs.at(-1);for(const [element,state] of isolated)element.inert=active&&element.contains(active)?false:state.original||state.count>0};

const visible=(element:HTMLElement)=>element.isConnected&&!element.closest('[hidden],[inert]')&&element.getClientRects().length>0&&getComputedStyle(element).visibility!=='hidden';
const controls=(root:HTMLElement)=>Array.from(root.querySelectorAll<HTMLElement>('a[href],button,input,select,textarea,summary,[tabindex],[contenteditable="true"]')).filter(element=>element.tabIndex>=0&&!element.matches(':disabled')&&visible(element));
const focusFirst=(root:HTMLElement)=>(controls(root)[0]??root).focus({preventScroll:true});

export function useDialogFocus(rootRef:RefObject<HTMLElement|null>,open:boolean,onClose:()=>void,restoreFocus:()=>boolean=()=>true):void{
 const closeRef=useRef(onClose),restoreRef=useRef(restoreFocus);closeRef.current=onClose;restoreRef.current=restoreFocus;
 useLayoutEffect(()=>{
  const root=rootRef.current;if(!open||!root)return;
  const previous=document.activeElement instanceof HTMLElement?document.activeElement:null;
  const backgrounds=new Set<HTMLElement>();
  const isolate=()=>{if(dialogs.at(-1)!==root)return;let node:HTMLElement=root;while(node.parentElement){for(const sibling of Array.from(node.parentElement.children)){if(sibling===node||!(sibling instanceof HTMLElement)||sibling.hasAttribute('data-dialog-backdrop')||sibling.hasAttribute('data-dialog-announcement')||['SCRIPT','STYLE','LINK'].includes(sibling.tagName)||backgrounds.has(sibling))continue;const state=isolated.get(sibling)??{count:0,original:sibling.inert};state.count++;isolated.set(sibling,state);backgrounds.add(sibling)}node=node.parentElement}refreshIsolation()};
  if(!dialogs.length){originalOverflow=document.body.style.overflow;document.body.style.overflow='hidden'}
  dialogs.push(root);isolate();focusFirst(root);
  const observer=new MutationObserver(isolate);observer.observe(document.body,{childList:true,subtree:true});
  const top=()=>dialogs.at(-1)===root;
  const keydown=(event:KeyboardEvent)=>{if(!top()||event.defaultPrevented)return;if(event.key==='Escape'){event.preventDefault();event.stopPropagation();closeRef.current();return}if(event.key!=='Tab')return;const nodes=controls(root),first=nodes[0],last=nodes.at(-1),active=document.activeElement;if(!first){event.preventDefault();root.focus({preventScroll:true})}else if(!root.contains(active)||active===root||(event.shiftKey&&active===first)){event.preventDefault();(event.shiftKey?last:first)?.focus()}else if(!event.shiftKey&&active===last){event.preventDefault();first.focus()}};
  const focusin=(event:FocusEvent)=>{if(top()&&event.target instanceof Node&&!root.contains(event.target))focusFirst(root)};
  document.addEventListener('keydown',keydown);document.addEventListener('focusin',focusin);
  return()=>{observer.disconnect();document.removeEventListener('keydown',keydown);document.removeEventListener('focusin',focusin);const index=dialogs.lastIndexOf(root);if(index>=0)dialogs.splice(index,1);for(const element of backgrounds){const state=isolated.get(element);if(!state)continue;if(--state.count===0){element.inert=state.original;isolated.delete(element)}}refreshIsolation();if(!dialogs.length)document.body.style.overflow=originalOverflow;const shouldRestore=restoreRef.current();queueMicrotask(()=>{const current=dialogs.at(-1);if(current){if(previous&&current.contains(previous)&&visible(previous))previous.focus({preventScroll:true});else focusFirst(current)}else if(shouldRestore){if(previous&&visible(previous))previous.focus({preventScroll:true});else document.querySelector<HTMLElement>('#main-content')?.focus({preventScroll:true})}})};
 },[open,rootRef]);
}

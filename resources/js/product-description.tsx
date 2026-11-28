import React from 'react';

function descriptionLinks(text:string){
 return text.split(/(https?:\/\/[^\s<>"']+)/g).map((part,index)=>{
  if(!/^https?:\/\//.test(part))return part;
  const url=part.replace(/[.,!?;:]+$/,'');
  return <React.Fragment key={index}><a href={url} target="_blank" rel="noopener noreferrer">{url}</a>{part.slice(url.length)}</React.Fragment>;
 });
}

export function ProductDescription({text}:{text:string}){
 const blocks=text.replace(/\r\n?/g,'\n').trim().split(/\n\s*\n/).filter(Boolean);
 return <div className="product-description">{blocks.map((block,index)=>{
  const lines=block.split('\n');
  if(lines.every(line=>/^\s*[•*-]\s+/.test(line)))return <ul key={index}>{lines.map((line,item)=><li key={item}>{descriptionLinks(line.replace(/^\s*[•*-]\s+/,''))}</li>)}</ul>;
  if(lines.length===1&&(/^[0-9]{1,2}[.)]\s+/.test(block)||/^#{1,3}\s+/.test(block)))return <h2 key={index}>{descriptionLinks(block.replace(/^#{1,3}\s+/,''))}</h2>;
  return <p key={index}>{descriptionLinks(block)}</p>;
 })}</div>;
}

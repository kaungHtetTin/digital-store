import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import {readFile,writeFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';

const publicWorker={name:'public-worker-version',apply:'build',async closeBundle(){
 const [manifest,source]=await Promise.all([readFile(new URL('./public/build/manifest.json',import.meta.url),'utf8'),readFile(new URL('./resources/js/service-worker.js',import.meta.url),'utf8')]);
 const files=await Promise.all(['offline.html','icon.svg','icon-192.png','icon-512.png'].map(path=>readFile(new URL('./public/'+path,import.meta.url))));
 const hash=createHash('sha256').update(manifest).update(source);files.forEach(file=>hash.update(file));
 const version=hash.digest('hex').slice(0,16);
 await writeFile(new URL('./public/sw.js',import.meta.url),source.replace('__BUILD_VERSION__',version));
}};
export default defineConfig({plugins: [laravel({input: ['resources/js/app.tsx'], refresh: true}), react(),publicWorker]});

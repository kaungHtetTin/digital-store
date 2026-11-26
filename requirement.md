I want to build a onlineshop website for selling digital products such as Chagpt, Gemini, Canva, etc. 

We need to build customer side web app and admin panel

How my business is working,
We will server as the reseller or agent for the service that sell the digital product.  The service already prvoide the API to purchcase the prdouct from them. 

Architecture, 

Service Provider => API they issued => our platform => customer

The API already provide the services or product list and how to puchase them. 

We will show these product list in our website with modified price. 
Price modification will make by the admin panel 

When a user purchase a product in our platform, 
we make a request to the service provider with the API key and purchase for that user. 

Currency flow,
The user need to pre topup to his/her balance in their account to purchase product. 

In topup process, the approvemnt is manual and they need to submmit the proof screenshot. 

So, In admin panel, we need
-User managment module
- Product management module
- Payment method CRUD system
- Topup approve system
- Mini Finanical ledger
- Auth and other requiement setting
- The system curreny will be MMK
-all other necessary function and feature

In user app
- Auth system,
- topup feature with history
- product purhcase system with history
- profile managment system
- all other necessary function and feature


Full documentation:
https://canboso.com/api/swagger

API list:
- GET /api/v2/telegram-buyer/products: List available products.
- POST /api/v2/telegram-buyer/purchase: Purchase products using wallet balance.

Note: The buyer must top up the wallet before calling the purchase API.


For technolog stack,
We will use laravel + react + sqlite

build the SPA or PWA


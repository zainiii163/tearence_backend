# worldwideadverts-backend

Laravel API for [Worldwide Adverts](https://worldwideadverts.info). Production: `https://api.worldwideadverts.info`.

## Local setup

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan jwt:secret
php artisan migrate
php artisan serve
```

The API runs at http://127.0.0.1:8000. Point the frontend `.env.development.local` at this URL if you want a local backend instead of production.

#!/usr/bin/env sh

# Start all services
./vendor/bin/sail up -d

# Install php dependencies
./vendor/bin/sail composer install

# Start reverd server
./vendor/bin/sail php artisan reverb:start >> ./storage/logs/reverb.log 2>&1 &

# Start horison server
./vendor/bin/sail php artisan horizon >> ./storage/logs/horizon.log 2>&1 &

# Start scheduler
./vendor/bin/sail php artisan schedule:work >> ./storage/logs/scheduler.log 2>&1 &

# Install npm dependencies
./vendor/bin/sail npm install

# Start npm
./vendor/bin/sail npm run dev

# Stop all services
./vendor/bin/sail down

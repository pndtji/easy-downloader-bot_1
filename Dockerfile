FROM php:8.2-apache

# Install dependencies
RUN apt-get update && \
    apt-get install -y \
    git \
    curl \
    libcurl4-openssl-dev \
    libonig-dev \
    libzip-dev \
    ffmpeg \
    python3-pip \
    && rm -rf /var/lib/apt/lists/*

# Install yt-dlp
RUN pip3 install --no-cache-dir yt-dlp

# Install PHP extensions
RUN docker-php-ext-install curl mbstring zip

# Enable Apache modules
RUN a2enmod rewrite

# Copy app files
COPY . /var/www/html/

# Set permissions
RUN chown -R www-data:www-data /var/www/html \
    && chmod 777 /var/www/html/downloads

# Create downloads directory
RUN mkdir -p /var/www/html/downloads

# Expose port
EXPOSE 80

# Start server
CMD ["apache2-foreground"]
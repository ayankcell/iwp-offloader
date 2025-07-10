#!/bin/bash

# Direktori sumber dan tujuan
SRC="vendor/aws/aws-sdk-php/src"
DEST="my-plugin/includes/aws-sdk"

# Buat direktori tujuan jika belum ada
mkdir -p "$DEST"

# Daftar file dan folder yang diperlukan untuk S3Client
NEEDED=(
  "AwsClientInterface.php"
  "AwsClient.php"
  "AwsClientTrait.php"
  "ClientResolver.php"
  "Multipart"
  "Command.php"
  "CommandInterface.php"
  "CommandPool.php"
  "Result.php"
  "ResultInterface.php"
  "Retry"
  "RetryMiddleware.php"
  "RetryMiddlewareV2.php"
  "Middleware.php"
  "HasDataTrait.php"
  "Credentials"
  "Configuration"
  "Signature"
  "PresignUrlMiddleware.php"
  "Endpoint"
  "Exception"
  "S3"
  "functions.php"
  "Sdk.php"
  "Handler"
  "HandlerList.php"
  "WrappedHttpHandler.php"
)

# Copy file/folder yang dibutuhkan
echo "Menyalin file yang dibutuhkan ke $DEST ..."
for item in "${NEEDED[@]}"; do
  if [ -e "$SRC/$item" ]; then
    cp -r "$SRC/$item" "$DEST/"
    echo "✅ $item"
  else
    echo "⚠️  Tidak ditemukan: $item"
  fi
done

echo "✅ Selesai. AWS SDK (S3 only) tersedia di $DEST"

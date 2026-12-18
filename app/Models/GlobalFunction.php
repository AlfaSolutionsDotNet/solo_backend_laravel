<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\PushNotifications;
use Illuminate\Support\Facades\Storage;

class GlobalFunction extends Model
{
    use HasFactory;

    public static function sendPushNotificationToAllUsers($title, $description)
    {
        PushNotifications::enqueue(PushNotifications::devices(), [
            'kind' => 'notifications', 'title' => $title, 'body' => $description,
        ]);
    }

    public static function deleteFile($url)
    {
        if ($url == null) {
            return;
        }
        
        // Define the base URLs for AWS, DigitalOcean, and Local storage
        $baseURLAWS = rtrim(env('ITEM_BASE_URL'), '/') . '/';
        $baseURLDO = rtrim(env('DO_SPACE_URL'), '/') . '/';
        $baseURLLocal = rtrim(env('APP_URL'), '/') . '/storage/';

        // Remove the base URLs from the given URL to get the file paths
        $fileNameAWS = str_replace($baseURLAWS, '', $url);
        $fileNameDO = str_replace($baseURLDO, '', $fileNameAWS);
        $publicUploadBase = rtrim(config('filesystems.public_upload_base_url'), '/') . '/';
        $fileNameLocal = str_replace([$baseURLLocal, $publicUploadBase], '', $url);

        // Check and delete the file from local storage
        if (Storage::disk('local')->exists('public/' . $fileNameLocal)) {
            Storage::disk('local')->delete('public/' . $fileNameLocal);
            return;
        }

        try {
            if (Storage::disk('digitalocean')->exists($fileNameDO)) {
                Storage::disk('digitalocean')->delete($fileNameDO);
                return;
            }
        } catch (\Exception $e) {

        }

        try {
            if (Storage::disk('s3')->exists($fileNameAWS)) {
                Storage::disk('s3')->delete($fileNameAWS);
            }
        } catch (\Exception $e) {
            
        }
    }

    public static function saveFileAndGivePath($file)
    {
        $storageType = Setting::first()->storage_type;

        $storageConfig = [
            1 => ['disk' => 's3', 'base_url' => env('ITEM_BASE_URL')],
            2 => ['disk' => 'digitalocean', 'base_url' => env('DO_SPACE_URL')],
        ];

        $storageDisk = $storageConfig[$storageType]['disk'] ?? 'public';
        $baseUrl = $storageConfig[$storageType]['base_url'] ?? config('filesystems.public_upload_base_url');
        $baseUrl = rtrim($baseUrl, '/') . '/';

        $fileName = time() . '_' . env('APP_NAME') . '_' . str_replace(" ", "_", $file->getClientOriginalName());
        $appName = env('APP_NAME') ? env('APP_NAME') . '/' : '';
        $filePath = ($storageDisk === 'public') ? 'uploads/' . $fileName : $appName . 'uploads/' . $fileName;

        Storage::disk($storageDisk)->put($filePath, file_get_contents($file), 'public');

        return $baseUrl . $filePath;
    }

    public static function saveFileInLocal($file, $filename)
    {
        if ($file != null) {
            // Define the full path to the public/assets/img directory
            $filePath = public_path('asset/img/' . $filename);

            // Check if the file already exists and delete it if necessary
            if (file_exists($filePath)) {
                unlink($filePath);  // Remove the existing file
            }

            // Move the uploaded file to the public/assets/img directory with the specified name
            $file->move(public_path('asset/img'), $filename);

            return $filePath; // Return the full path to the file
        } else {
            return null;
        }
    }
}
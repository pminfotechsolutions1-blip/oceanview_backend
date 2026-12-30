<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;

class DatabaseBackupController extends Controller
{
    private function generateSqlDump()
    {
        $dbName = config('database.connections.mysql.database');
        $tables = DB::select('SHOW TABLES');
        $dbProp = 'Tables_in_' . $dbName;

        $sql = "-- Database Export: {$dbName}\n";
        $sql .= "-- Exported at: " . Carbon::now()->toDateTimeString() . "\n\n";
        $sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        foreach ($tables as $tableObj) {
            $tableName = $tableObj->$dbProp ?? array_values((array) $tableObj)[0];

            // Table structure
            $createTableStmt = DB::select("SHOW CREATE TABLE `{$tableName}`");
            $createSql = $createTableStmt[0]->{'Create Table'} ?? null;
            if ($createSql) {
                $sql .= "DROP TABLE IF EXISTS `{$tableName}`;\n";
                $sql .= $createSql . ";\n\n";
            }

            // Table data
            $rows = DB::table($tableName)->get();
            if ($rows->count() > 0) {
                foreach ($rows->chunk(100) as $chunk) {
                    $insertSql = "INSERT INTO `{$tableName}` VALUES ";
                    $valuesArr = [];
                    foreach ($chunk as $row) {
                        $vals = [];
                        foreach ((array) $row as $val) {
                            if (is_null($val)) {
                                $vals[] = 'NULL';
                            } else {
                                $escaped = str_replace(["\\", "'", "\"", "\x00", "\n", "\r", "\x1a"], ["\\\\", "\\'", "\\\"", "\\0", "\\n", "\\r", "\\Z"], (string) $val);
                                $vals[] = "'" . $escaped . "'";
                            }
                        }
                        $valuesArr[] = "(" . implode(", ", $vals) . ")";
                    }
                    $sql .= $insertSql . implode(",\n", $valuesArr) . ";\n";
                }
                $sql .= "\n";
            }
        }

        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        return $sql;
    }

    public function downloadDump(Request $request)
    {
        try {
            $sql = $this->generateSqlDump();
            $filename = "hotel_db_backup_" . Carbon::now()->format('Y_m_d_H_i_s') . ".sql";

            // If user passed send_email=true or email in request, also send email
            $recipient = $request->input('email');
            if ($request->boolean('send_email') || !empty($recipient)) {
                $this->sendEmailBackupProcess($sql, $filename, $recipient);
            }

            return response($sql, 200, [
                'Content-Type' => 'text/plain',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Database export failed: ' . $e->getMessage()
            ], 500);
        }
    }

    public function sendEmailBackup(Request $request)
    {
        try {
            $request->validate([
                'email' => 'nullable|email'
            ]);

            // Backup mail is only for daily users logging out; admins never trigger it
            if (strtolower((string) optional($request->user())->role) !== 'user') {
                return response()->json([
                    'success' => false,
                    'skipped' => true,
                    'message' => 'Backup email is sent only for user logout',
                ]);
            }

            // The browser has already logged out and may close; finish the dump and mail regardless
            ignore_user_abort(true);
            set_time_limit(300);

            $sql = $this->generateSqlDump();
            $filename = "hotel_db_backup_" . Carbon::now()->format('Y_m_d_H_i_s') . ".sql";
            $recipient = $request->input('email');

            $sentTo = $this->sendEmailBackupProcess($sql, $filename, $recipient);

            return response()->json([
                'success' => true,
                'message' => "Database backup .sql file successfully sent to {$sentTo}",
                'filename' => $filename
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Email sending failed: ' . $e->getMessage()
            ], 500);
        }
    }

    private function sendEmailBackupProcess($sqlContent, $filename, $recipient = null)
    {
        $toEmail = $recipient ?: env('MAIL_TO_ADDRESS', 'manikantaayinam1@gmail.com');

        Mail::raw("Hello,\n\nPlease find attached the Database Backup .sql file for Marina Grand Hotel.\n\nExported at: " . Carbon::now()->toDateTimeString() . "\n\nBest Regards,\nMarina Grand Hotel System", function ($message) use ($sqlContent, $filename, $toEmail) {
            $message->to($toEmail)
                ->subject('Hotel Database Backup - ' . Carbon::now()->format('d M Y H:i'));

            $message->attachData($sqlContent, $filename, [
                'mime' => 'text/plain',
            ]);
        });

        return $toEmail;
    }
}

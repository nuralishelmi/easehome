

<?php

session_start();



require_once "../config/database.php";
require_once "../includes/notification_helper.php";



// Safe output helper.

if (!function_exists("e")) {

    function e($value): string {

        return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");

    }

}



if (

    !isset($_SESSION["user_id"]) ||

    !isset($_SESSION["role"]) ||

    $_SESSION["role"] !== "admin"

) {

    header("Location: ../login.php");

    exit();

}



$current_page = basename($_SERVER["PHP_SELF"]);

$admin_name = $_SESSION["full_name"] ?? "Administrator";
$unread_notifications = getUnreadNotificationCount($conn, (int)$_SESSION["user_id"]);

// Fetch the latest five notifications for the logged-in administrator.
$notification_stmt = $conn->prepare("
    SELECT notification_id, title, message, type, is_read, created_at
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 5
");
$recent_notifications = false;
if ($notification_stmt) {
    $admin_user_id = (int)$_SESSION["user_id"];
    $notification_stmt->bind_param("i", $admin_user_id);
    $notification_stmt->execute();
    $recent_notifications = $notification_stmt->get_result();
    $notification_stmt->close();
}

$message = "";

$message_type = "success";



// CSRF protection.

if (empty($_SESSION["csrf_token"])) {

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

}



if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf_token = $_POST["csrf_token"] ?? "";



    if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {

        die("Invalid request. Please refresh the page and try again.");

    }



    $action = $_POST["action"] ?? "";



    if ($action === "add") {

        $category_name = trim($_POST["category_name"] ?? "");

        $description = trim($_POST["description"] ?? "");



        if ($category_name === "" || $description === "") {

            $message = "Please complete all fields.";

            $message_type = "danger";

        } else {

            $check = $conn->prepare(

                "SELECT category_id FROM service_categories WHERE category_name = ?"

            );

            $check->bind_param("s", $category_name);

            $check->execute();



            if ($check->get_result()->num_rows > 0) {

                $message = "This category already exists.";

                $message_type = "warning";

            } else {

                $insert = $conn->prepare(

                    "INSERT INTO service_categories (category_name, description) VALUES (?, ?)"

                );

                $insert->bind_param("ss", $category_name, $description);



                if ($insert->execute()) {

                    $message = "Category added successfully.";

                } else {

                    $message = "Unable to add category.";

                    $message_type = "danger";

                }

                $insert->close();

            }

            $check->close();

        }



    } elseif ($action === "edit") {

        $category_id = (int)($_POST["category_id"] ?? 0);

        $category_name = trim($_POST["category_name"] ?? "");

        $description = trim($_POST["description"] ?? "");



        if ($category_id <= 0 || $category_name === "" || $description === "") {

            $message = "Please complete all fields.";

            $message_type = "danger";

        } else {

            $check = $conn->prepare(

                "SELECT category_id

                 FROM service_categories

                 WHERE category_name = ? AND category_id <> ?"

            );

            $check->bind_param("si", $category_name, $category_id);

            $check->execute();



            if ($check->get_result()->num_rows > 0) {

                $message = "Another category already uses this name.";

                $message_type = "warning";

            } else {

                $update = $conn->prepare(

                    "UPDATE service_categories

                     SET category_name = ?, description = ?

                     WHERE category_id = ?"

                );

                $update->bind_param("ssi", $category_name, $description, $category_id);



                if ($update->execute() && $update->affected_rows >= 0) {

                    $message = "Category updated successfully.";

                } else {

                    $message = "Unable to update category.";

                    $message_type = "danger";

                }

                $update->close();

            }

            $check->close();

        }



    } elseif ($action === "delete") {

        $category_id = (int)($_POST["category_id"] ?? 0);



        if ($category_id <= 0) {

            $message = "Invalid category.";

            $message_type = "danger";

        } else {

            $check = $conn->prepare(

                "SELECT request_id FROM service_requests WHERE category_id = ? LIMIT 1"

            );

            $check->bind_param("i", $category_id);

            $check->execute();

            $is_used = $check->get_result()->num_rows > 0;

            $check->close();



            if ($is_used) {

                $message = "This category is already used in service requests and cannot be deleted.";

                $message_type = "warning";

            } else {

                $check = $conn->prepare(

                    "SELECT provider_id FROM provider_services WHERE category_id = ? LIMIT 1"

                );

                $check->bind_param("i", $category_id);

                $check->execute();

                $is_assigned = $check->get_result()->num_rows > 0;

                $check->close();



                if ($is_assigned) {

                    $message = "This category is assigned to a provider and cannot be deleted.";

                    $message_type = "warning";

                } else {

                    $delete = $conn->prepare(

                        "DELETE FROM service_categories WHERE category_id = ?"

                    );

                    $delete->bind_param("i", $category_id);



                    if ($delete->execute() && $delete->affected_rows > 0) {

                        $message = "Category deleted successfully.";

                    } else {

                        $message = "Unable to delete category.";

                        $message_type = "danger";

                    }

                    $delete->close();

                }

            }

        }

    }

}



// Retrieve categories and usage counts.

$sql = "

    SELECT

        sc.category_id,

        sc.category_name,

        sc.description,

        (

            SELECT COUNT(*)

            FROM service_requests sr

            WHERE sr.category_id = sc.category_id

        ) AS request_count,

        (

            SELECT COUNT(*)

            FROM provider_services ps

            WHERE ps.category_id = sc.category_id

        ) AS provider_count

    FROM service_categories sc

    ORDER BY sc.category_id ASC

";



$categories = $conn->query($sql);

$total_categories = $categories ? $categories->num_rows : 0;



// Retrieve category selected for editing.

$edit_category = null;

if (isset($_GET["edit"])) {

    $edit_id = (int)$_GET["edit"];



    if ($edit_id > 0) {

        $edit_stmt = $conn->prepare(

            "SELECT category_id, category_name, description

             FROM service_categories

             WHERE category_id = ?"

        );

        $edit_stmt->bind_param("i", $edit_id);

        $edit_stmt->execute();

        $edit_category = $edit_stmt->get_result()->fetch_assoc();

        $edit_stmt->close();

    }

}

?>



<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Service Categories | EaseHome</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

<link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800;900&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

<style>

:root{

 --cream:#F4EEE7;--paper:#FFFCF8;--brown:#4B2A24;--brown-soft:#65483F;

 --muted:#88756E;--blue:#7892A8;--blue-deep:#49677F;--blue-soft:#C8D9E8;

 --blue-pale:#EEF3F7;--pink:#E7C9C5;--line:#E3D5CC;--sage:#DCE7D8;

 --gold:#F0E3C9;--rose:#A96F68;

}

*{box-sizing:border-box}

body{

 margin:0;min-height:100vh;

 /* Soft home-interior photo with a warm cream wash to keep text readable. */

 background-image:

  linear-gradient(115deg,rgba(244,238,231,.88),rgba(244,238,231,.82)),

  url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=2200&q=85');

 background-position:center,center;

 background-size:cover,cover;

 background-attachment:fixed,fixed;

 background-repeat:no-repeat,no-repeat;

 color:var(--brown-soft);font-family:'Nunito',sans-serif;overflow-x:hidden

}

a{text-decoration:none}

.admin-topbar{

 position:sticky;top:0;z-index:1050;

 display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:24px;

 width:100%;min-height:57px;padding:7px 4.5%;margin:0;

 background:#FFFCF8;border-bottom:1px solid var(--line)

}

.admin-brand{

 display:inline-flex;align-items:center;gap:8px;width:fit-content;margin:0;padding:0;

 color:var(--brown)!important;white-space:nowrap;text-decoration:none

}

.admin-brand span{

 color:var(--brown);font-family:'Caveat',cursive;font-size:31px;font-weight:700;line-height:1

}

.admin-brand i{color:var(--brown);font-size:19px}

.admin-navlinks{

 display:flex;justify-content:center;align-items:center;

 gap:clamp(13px,2vw,27px);white-space:nowrap

}

.admin-navlinks a{

 position:relative;padding:0;color:var(--brown);font-family:'Nunito',sans-serif;

 font-size:9px;font-weight:900;letter-spacing:.65px;line-height:1.2;

 text-transform:uppercase;text-decoration:none;transition:color .2s

}

.admin-navlinks a:hover,.admin-navlinks a.active{color:var(--blue-deep)}

.admin-navlinks a.active:after{

 content:"";position:absolute;left:0;right:0;bottom:-8px;height:2px;background:var(--rose)

}

.admin-navright{display:flex;align-items:center;justify-content:flex-end;gap:9px}

.admin-navright a{

 position:relative;display:inline-flex;align-items:center;justify-content:center;

 width:31px;height:31px;min-width:31px;padding:0;border:0;border-radius:50%;

 background:var(--pink);color:var(--brown);font-size:14px;text-decoration:none;transition:.2s

}

.admin-navright a:hover{background:var(--blue-soft);color:var(--brown)}

.admin-navright a i{font-size:15px}

.page-shell{position:relative;width:min(1480px,92%);margin:0 auto;padding:42px 0 30px}

.page-shell:before{

 content:"";position:absolute;top:28px;right:1%;width:120px;height:120px;

 border:1px solid rgba(120,146,168,.18);border-radius:50%;pointer-events:none

}

.page-shell:after{

 content:"";position:absolute;top:52px;right:calc(1% + 20px);width:80px;height:80px;

 border:1px solid rgba(169,111,104,.16);border-radius:50%;pointer-events:none

}

.page-intro{position:relative;z-index:1;display:flex;justify-content:space-between;align-items:flex-end;gap:20px;margin-bottom:24px;padding:9px 0 20px;border-bottom:1px solid rgba(227,213,204,.85)}

.eyebrow{display:flex;align-items:center;gap:8px;margin-bottom:8px;color:var(--blue-deep);font-size:10px;font-weight:900;letter-spacing:1.7px;text-transform:uppercase}

.eyebrow:before{content:"";width:24px;height:2px;background:var(--blue)}

.page-intro h1{margin:0;color:var(--brown);font-family:'Playfair Display',Georgia,serif;font-size:clamp(26px,3vw,36px);font-weight:600;letter-spacing:-.5px}

.page-intro h1 i{margin-right:8px;color:var(--blue);font-size:.82em;vertical-align:2px}

.page-intro p{margin:8px 0 0;color:var(--muted);font-size:13px}

.intro-note{display:inline-flex;align-items:center;gap:9px;padding:10px 14px;border:1px solid var(--line);border-radius:999px;background:var(--paper);color:var(--brown-soft);font-size:11px;font-weight:800;white-space:nowrap}

.intro-note i{color:var(--blue);font-size:15px}

.alert{border:0;border-radius:12px;padding:13px 17px;margin-bottom:18px;font-size:13px;font-weight:800}

.alert-success{background:var(--sage);color:#435C45}.alert-danger{background:#EBCDC8;color:#793F39}.alert-warning{background:var(--gold);color:#795B2D}

.overview{display:grid;grid-template-columns:1fr;gap:13px;margin-bottom:20px}

.overview-card{display:flex;align-items:center;justify-content:space-between;min-height:100px;padding:18px 21px;border:1px solid var(--line);border-radius:14px;background:var(--paper)}

.overview-card.primary{

 position:relative;isolation:isolate;overflow:hidden;

 background:linear-gradient(112deg,#4B2A24 0%,#65483F 66%,#49677F 140%);

 border-color:transparent;color:var(--paper)

}

.overview-card.primary:before,.overview-card.primary:after{

 content:"";position:absolute;z-index:-1;border:1px solid rgba(200,217,232,.22);border-radius:50%

}

.overview-card.primary:before{width:170px;height:170px;right:62px;top:-92px}

.overview-card.primary:after{width:120px;height:120px;right:18px;top:-55px}

.overview-card small{display:block;margin-bottom:6px;font-size:9px;font-weight:900;letter-spacing:1px;text-transform:uppercase;opacity:.75}

.overview-card strong{display:block;font-family:'Playfair Display',serif;font-size:30px;line-height:1}

.overview-card p{margin:6px 0 0;font-size:10px;opacity:.72}

.overview-icon{display:grid;place-items:center;width:48px;height:48px;border:1px solid rgba(200,217,232,.28);border-radius:15px;background:rgba(200,217,232,.15);color:var(--blue-soft);font-size:21px;transform:rotate(4deg)}

.overview-card.primary .overview-icon{background:rgba(200,217,232,.18);color:var(--blue-soft)}

.content-layout{display:grid;grid-template-columns:350px minmax(0,1fr);gap:18px;align-items:start}

.form-panel{

 position:sticky;top:77px;padding:24px 22px 22px;border:1px solid var(--line);

 border-radius:15px;background:linear-gradient(180deg,#FFFCF8 0%,#FAF6F0 100%);

 box-shadow:0 8px 24px rgba(75,42,36,.055);overflow:hidden

}

.form-panel:before{content:"";display:block;height:4px;margin:-24px -22px 20px;background:linear-gradient(90deg,var(--brown) 0%,var(--blue) 72%,var(--pink) 100%)}

.section-kicker{margin-bottom:6px;color:var(--blue-deep);font-size:9px;font-weight:900;letter-spacing:1.3px;text-transform:uppercase}

.form-panel h2,.list-heading h2{margin:0;color:var(--brown);font-family:'Playfair Display',Georgia,serif;font-size:21px;font-weight:600}

.form-panel>p{margin:7px 0 19px;color:var(--muted);font-size:11px;line-height:1.6}

.form-label{margin-bottom:7px;color:var(--brown);font-size:11px;font-weight:900}

.form-control{min-height:43px;padding:10px 12px;border:1px solid var(--line);border-radius:9px;background:var(--paper);color:var(--brown-soft);font-family:'Nunito',sans-serif;font-size:12px}

textarea.form-control{min-height:125px;resize:vertical}

.form-control:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(120,146,168,.16)}

.form-control::placeholder{color:#AA9992}

.btn-primary-custom,.btn-cancel{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:40px;padding:9px 14px;border:0;border-radius:9px;font-family:'Nunito',sans-serif;font-size:11px;font-weight:900;transition:.2s}

.btn-primary-custom{background:var(--brown);color:var(--paper)}

.btn-primary-custom:hover{background:var(--brown-soft);color:white}

.btn-cancel{border:1px solid var(--line);background:var(--blue-pale);color:var(--blue-deep)}

.btn-cancel:hover{background:var(--blue-soft);color:var(--brown)}

.form-tip{display:flex;gap:9px;margin-top:17px;padding-top:15px;border-top:1px solid var(--line);color:var(--muted);font-size:10px;line-height:1.6}

.form-tip i{color:var(--blue);font-size:14px}

.list-area{min-width:0}

.list-heading{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;margin:1px 0 13px}

.list-heading p{margin:5px 0 0;color:var(--muted);font-size:11px}

.count-pill{padding:7px 11px;border-radius:999px;background:var(--blue-pale);color:var(--blue-deep);font-size:10px;font-weight:900;white-space:nowrap}

.category-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px}

.category-card{

 position:relative;display:flex;flex-direction:column;min-width:0;padding:19px;

 border:1px solid var(--line);border-radius:15px;

 background:linear-gradient(145deg,#FFFCF8 0%,#FFFCF8 72%,#F3F6F8 100%);

 box-shadow:0 4px 14px rgba(75,42,36,.04);

 transition:transform .18s ease,box-shadow .18s ease;overflow:hidden

}

.category-card:after{

 content:"";position:absolute;top:-32px;right:-32px;width:88px;height:88px;

 border:1px solid rgba(120,146,168,.17);border-radius:50%;pointer-events:none

}

.category-card:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(75,42,36,.08)}

.category-card-top{display:flex;align-items:flex-start;gap:11px;padding-bottom:13px;border-bottom:1px solid #EEE5DE}

.category-symbol{display:grid;place-items:center;flex:0 0 45px;width:45px;height:45px;border:1px solid rgba(120,146,168,.15);border-radius:14px;background:linear-gradient(145deg,#EEF3F7,#DCE7EF);color:var(--blue-deep);font-size:19px;box-shadow:0 4px 9px rgba(73,103,127,.08)}

.category-identity{flex:1;min-width:0}

.category-id{display:block;margin:1px 0 4px;color:var(--muted);font-size:9px;font-weight:900;letter-spacing:.5px}

.category-name{margin:0;color:var(--brown);font-size:14px;font-weight:900;overflow-wrap:anywhere}

.category-description{flex:1;min-height:58px;padding:13px 0;color:var(--muted);font-size:11px;line-height:1.65;overflow-wrap:anywhere}

.usage-row{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:13px}

.usage-chip{display:flex;align-items:center;gap:8px;padding:10px;border:1px solid rgba(120,146,168,.10);border-radius:10px;background:linear-gradient(135deg,var(--blue-pale),#F7FAFC);color:var(--blue-deep)}

.usage-chip.provider{background:linear-gradient(135deg,#F5EEE7,#FBF7F2);border-color:rgba(101,72,63,.08);color:var(--brown-soft)}

.usage-chip i{font-size:14px}

.usage-chip span{display:block;font-size:8px;font-weight:900;letter-spacing:.45px;text-transform:uppercase;opacity:.8}

.usage-chip strong{display:block;margin-top:1px;font-size:12px}

.card-actions{display:flex;align-items:center;gap:7px;padding-top:12px;border-top:1px solid #EEE5DE}

.btn-edit,.btn-delete,.btn-in-use{display:inline-flex;align-items:center;justify-content:center;gap:5px;min-height:32px;padding:7px 10px;border:0;border-radius:8px;font-family:'Nunito',sans-serif;font-size:10px;font-weight:900;white-space:nowrap}

.btn-edit{background:var(--gold);color:#795B2D}.btn-edit:hover{background:#E8D7B5;color:#684B22}

.btn-delete{background:#F4E1DE;color:#914E48}.btn-delete:hover{background:#EBCDC8;color:#793F39}

.btn-in-use{background:#E9E0D8;color:#65544D;cursor:not-allowed}

.empty-state{grid-column:1/-1;padding:55px 20px;border:1px dashed var(--blue-soft);border-radius:14px;background:var(--paper);text-align:center;color:var(--muted)}

.empty-state i{display:block;margin-bottom:11px;color:var(--blue);font-size:32px}

.empty-state strong{display:block;margin-bottom:5px;color:var(--brown);font-family:'Playfair Display',serif;font-size:18px}

.empty-state p{margin:0;font-size:11px}

.provider-dashboard-footer{width:91.5%;max-width:1500px;margin:0 auto;padding:17px 12px 20px;border-top:1px solid var(--line);color:var(--brown);font-size:9px;letter-spacing:1.15px;text-align:center;background:var(--cream)}

@media(max-width:1100px){.admin-topbar{padding-right:3%;padding-left:3%;gap:12px}.admin-navlinks{gap:13px}.content-layout{grid-template-columns:300px minmax(0,1fr)}.category-grid{grid-template-columns:1fr}}

@media(max-width:850px){.admin-topbar{display:flex;flex-wrap:wrap;justify-content:space-between;padding:11px 18px}.admin-navlinks{order:3;width:100%;justify-content:center;flex-wrap:wrap;gap:12px 20px;padding:5px 0 3px}.admin-navright{margin-left:auto}.content-layout{grid-template-columns:1fr}.form-panel{position:static}.category-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}

@media(max-width:600px){.admin-navlinks{gap:10px 14px}.admin-navlinks a{font-size:9px}.admin-navright{gap:4px}.page-shell{width:92%;padding-top:29px}.page-intro{align-items:flex-start;flex-direction:column}.overview{grid-template-columns:1fr;gap:9px}.overview-card.primary{grid-column:1/-1}.overview-card{min-height:90px;padding:14px}.overview-card strong{font-size:25px}.category-grid{grid-template-columns:1fr}.form-panel{padding:17px}.list-heading{align-items:flex-start}}



/* EaseHome accent refresh: stronger brown and blue details */

.page-intro {

    border-bottom: 2px solid rgba(73, 103, 127, .28);

}

.eyebrow {

    color: #355B78;

}

.eyebrow:before {

    background: #355B78;

    height: 3px;

    width: 30px;

}

.page-intro h1 {

    color: #3D211C;

    text-shadow: 0 1px 0 rgba(255,255,255,.45);

}

.page-intro h1 i,

.intro-note i {

    color: #356B94;

}

.intro-note {

    border: 1px solid #9BB6CC;

    box-shadow: 0 4px 12px rgba(53, 91, 120, .09);

}

.form-panel {

    border: 1px solid #D6B9A9;

    border-top: 4px solid #4B2A24;

    background: linear-gradient(160deg, #FFFCF8 0%, #F8F0E8 100%);

    box-shadow: 0 10px 26px rgba(75, 42, 36, .10);

}

.form-panel:before {

    display: none;

}

.section-kicker {

    color: #355F80;

}

.form-label {

    color: #3D211C;

}

.form-control {

    border-color: #D8BDAE;

}

.form-control:focus {

    border-color: #4F7898;

    box-shadow: 0 0 0 3px rgba(73, 103, 127, .18);

}

.btn-primary-custom {

    background: linear-gradient(135deg, #4B2A24 0%, #65483F 100%);

    box-shadow: 0 4px 10px rgba(75, 42, 36, .18);

}

.btn-primary-custom:hover {

    background: linear-gradient(135deg, #355F80 0%, #49677F 100%);

}

.form-tip {

    border-top: 1px solid #D8BDAE;

}

.form-tip i {

    color: #356B94;

}

.list-heading h2 {

    color: #3D211C;

}

.count-pill {

    background: #D7E6F1;

    color: #294F6C;

    border: 1px solid #A9C3D8;

    box-shadow: 0 3px 9px rgba(53, 91, 120, .08);

}

.category-card {

    border: 1px solid #D8BDAE;

    background: linear-gradient(145deg, #FFFCF8 0%, #FFF9F2 68%, #EAF1F6 100%);

    box-shadow: 0 5px 16px rgba(75, 42, 36, .075);

}

.category-card:before {

    content: "";

    position: absolute;

    top: 0;

    left: 0;

    right: 0;

    height: 4px;

    background: linear-gradient(90deg, #4B2A24 0%, #49677F 58%, #C58A78 100%);

}

.category-card:after {

    border-color: rgba(73, 103, 127, .26);

}

.category-card:hover {

    border-color: #91AEC5;

    box-shadow: 0 10px 24px rgba(53, 91, 120, .13);

}

.category-card-top {

    border-bottom: 1px solid #E3CFC2;

}

.category-symbol {

    border: 1px solid #8EACC3;

    background: linear-gradient(145deg, #BBD3E5 0%, #8FB2CE 100%);

    color: #244C69;

    box-shadow: 0 5px 12px rgba(53, 91, 120, .18);

}

.category-id {

    color: #49677F;

}

.category-name {

    color: #43251F;

}

.category-description {

    color: #765E54;

}

.usage-chip {

    background: linear-gradient(135deg, #DCEAF4 0%, #C8DCEB 100%);

    border: 1px solid #A9C3D8;

    color: #294F6C;

}

.usage-chip.provider {

    background: linear-gradient(135deg, #F1E2D6 0%, #E8D1C0 100%);

    border: 1px solid #D7B9A7;

    color: #56372E;

}

.usage-chip span {

    opacity: 1;

}

.card-actions {

    border-top: 1px solid #E3CFC2;

}

.btn-edit {

    background: #E8D4A8;

    color: #634719;

}

.btn-edit:hover {

    background: #DDBE78;

    color: #4B3513;

}

.btn-delete {

    background: #EBC8C1;

    color: #783C35;

}

.btn-delete:hover {

    background: #DFA69B;

    color: #602C27;

}

.btn-in-use {

    background: #E6DDD5;

    color: #5B4941;

}

.empty-state {

    border-color: #91AEC5;

    background: linear-gradient(145deg, #FFFCF8, #EAF1F6);

}

.empty-state i {

    color: #356B94;

}

.provider-dashboard-footer {

    border-top: 1px solid #D8BDAE;

    color: #56372E;

}

@media (prefers-reduced-motion: no-preference) {

    .category-symbol,

    .btn-primary-custom,

    .btn-edit,

    .btn-delete {

        transition: *background* .2s ease, color .2s ease, box-shadow .2s ease, transform .2s ease;

    }

    .btn-edit:hover,

    .btn-delete:hover {

        transform: translateY(-1px);

    }

}







/* Playful EaseHome storefront-inspired treatment for the category manager */

.admin-topbar {

    position: sticky;

    isolation: isolate;

    border-bottom: 0;

    box-shadow: 0 3px 14px rgba(75, 42, 36, .08);

}

.admin-topbar::after {

    content: "";

    position: absolute;

    z-index: -1;

    left: 0;

    right: 0;

    bottom: -23px;

    height: 24px;

    background:

      radial-gradient(ellipse 42px 24px at 42px 0, #6F9FC6 98%, transparent 100%)

      0 0 / 84px 24px repeat-x;

    pointer-events: none;

}

.page-shell {

    padding-top: 57px;

}

.page-intro {

    padding: 22px 25px 25px;

    margin-bottom: 25px;

    border: 1px solid rgba(73, 103, 127, .16);

    border-bottom: 5px solid #6F9FC6;

    border-radius: 0 0 25px 25px;

    background: linear-gradient(110deg, rgba(255,252,248,.97) 0%, rgba(239,246,251,.94) 58%, rgba(255,246,239,.96) 100%);

    box-shadow: 0 9px 24px rgba(75, 42, 36, .07);

    overflow: hidden;

}

.page-intro::after {

    content: "";

    position: absolute;

    width: 170px;

    height: 90px;

    right: 20%;

    bottom: -65px;

    border: 15px solid rgba(111,159,198,.13);

    border-radius: 50%;

    pointer-events: none;

}

.page-intro h1 i {

    display: inline-grid;

    place-items: center;

    width: 43px;

    height: 43px;

    margin-right: 10px;

    border-radius: 14px;

    background: #DCEAF5;

    color: #356B94;

    box-shadow: 0 4px 10px rgba(53,107,148,.13);

}

.intro-note {

    position: relative;

    z-index: 1;

    border: 2px solid #A9C7DE;

    background: #F8FCFF;

    color: #3D211C;

}

.content-layout {

    gap: 22px;

}

.form-panel {

    border: 1px solid #D7B9A7;

    border-radius: 20px;

    background: linear-gradient(160deg, rgba(255,252,248,.98), rgba(248,240,232,.96));

    box-shadow: 0 12px 28px rgba(75,42,36,.12);

}

.form-panel::after {

    content: "";

    display: block;

    height: 12px;

    margin: 17px -22px -22px;

    background: radial-gradient(circle at 12px 0, #6F9FC6 11px, transparent 12px) 0 0 / 24px 12px repeat-x;

    opacity: .8;

}

.section-kicker {

    display: inline-block;

    padding: 6px 10px;

    margin-bottom: 10px;

    border-radius: 999px;

    background: #4B2A24;

    color: #FFFCF8;

}

.category-card {

    border: 1px solid #D8BDAE;

    border-radius: 20px;

    background: linear-gradient(145deg, rgba(255,252,248,.98), rgba(247,250,252,.96));

    box-shadow: 0 7px 19px rgba(75,42,36,.09);

}

.category-card::before {

    height: 7px;

    background: repeating-linear-gradient(90deg, #4B2A24 0 34px, #6F9FC6 34px 68px, #A9C7DE 68px 102px);

    border-radius: 20px 20px 0 0;

}

.category-card::after {

    width: 105px;

    height: 105px;

    top: -58px;

    right: -40px;

    border: 13px solid rgba(111,159,198,.12);

}

.category-card-top {

    border-bottom: 2px solid #E9D8CC;

}

.category-symbol {

    width: 52px;

    height: 52px;

    flex-basis: 52px;

    border-radius: 17px;

    background: linear-gradient(145deg, #DCEAF5, #8FB5D3);

    color: #244C69;

    border: 1px solid #91B3CE;

    box-shadow: 0 5px 12px rgba(53,107,148,.17);

}

.usage-chip {

    border-radius: 13px;

    background: linear-gradient(135deg, #E2EFF8, #C9DFEF);

    border-color: #B2CDE1;

}

.usage-chip.provider {

    background: linear-gradient(135deg, #F5E7DC, #EBD3C1);

    border-color: #D9BBA8;

}

.btn-primary-custom {

    border-radius: 999px;

    padding-left: 19px;

    padding-right: 19px;

}

.btn-edit {

    border-radius: 999px;

    background: #4B2A24;

    color: #FFFCF8;

}

.btn-edit:hover {

    background: #356B94;

    color: #fff;

}

.btn-delete {

    border-radius: 999px;

}

.btn-in-use {

    border-radius: 999px;

    background: #DCEAF5;

    color: #355B78;

}

.count-pill {

    background: #DCEAF5;

    border: 1px solid #A9C7DE;

    color: #294F6C;

}

.provider-dashboard-footer {

    background: rgba(244,238,231,.88);

}

@media (max-width: 850px) {

    .page-shell { padding-top: 48px; }

    .page-intro { padding: 19px; }

    .admin-topbar::after { bottom: -17px; height: 18px; background-size: 64px 18px; background-image: radial-gradient(ellipse 32px 18px at 32px 0, #6F9FC6 98%, transparent 100%); }

}



/* Homepage-inspired storefront styling for the Manage Categories admin page */

.announcement-bar{

 display:flex;align-items:center;justify-content:space-between;gap:16px;min-height:36px;padding:7px 5.5%;

 background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F);color:#FFF9F2;font-size:10px;font-weight:800;letter-spacing:.25px

}

.announcement-bar span{display:flex;align-items:center;gap:8px;white-space:nowrap}

.announcement-bar i{color:#DCEAF5}

.admin-topbar{min-height:76px;padding-top:10px;padding-bottom:10px}

.admin-brand span{font-size:34px}

.admin-navlinks a{font-size:10px}

.admin-navlinks a.active:after{height:4px;bottom:-13px;border-radius:8px;background:#6F9FC6}

.admin-navright a{width:36px;height:36px;min-width:36px;background:#F0D4C9}

.admin-topbar::after{bottom:-25px;height:26px;background:radial-gradient(ellipse 44px 26px at 44px 0,#6F9FC6 98%,transparent 100%) 0 0/88px 26px repeat-x}

body{background-color:#F8F1E9;background-image:linear-gradient(rgba(250,245,239,.90),rgba(250,245,239,.94)),url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=2200&q=85');background-position:center top;background-size:cover;background-attachment:fixed;background-repeat:no-repeat}

.page-shell{width:min(1500px,94%);padding-top:62px}

.hero-panel{position:relative;display:grid;grid-template-columns:1fr 1fr;gap:0;min-height:345px;margin-bottom:42px;padding:0;border:0;border-radius:28px;overflow:hidden;background:#FFF9F2;box-shadow:0 12px 32px rgba(75,42,36,.12)}

.hero-photo{min-height:345px;background-image:url('https://images.unsplash.com/photo-1600210492486-724fe5c67fb0?auto=format&fit=crop&w=1200&q=85');background-size:cover;background-position:center;border:12px solid #FFF9F2;border-radius:28px}

.hero-copy{position:relative;display:flex;flex-direction:column;justify-content:center;align-items:flex-start;padding:34px 7% 34px 5%;background:linear-gradient(135deg,#FFF9F2 0%,#F4F7FA 100%)}

.hero-copy .eyebrow{margin-bottom:14px;color:#49677F}

.hero-copy h1{max-width:560px;font-family:'Playfair Display',Georgia,serif;font-size:clamp(30px,3.3vw,46px);line-height:1.12;font-weight:700;letter-spacing:-.7px;color:#4B2A24}

.hero-copy h1 i{display:inline-grid;place-items:center;width:43px;height:43px;margin-right:9px;border-radius:14px;background:#DCEAF5;color:#356B94;font-size:22px;vertical-align:5px}

.hero-copy p{max-width:480px;margin:15px 0 20px;color:#78645B;font-size:14px;line-height:1.7}

.hero-action{display:inline-flex;align-items:center;gap:10px;padding:13px 22px;border-radius:999px;background:#4B2A24;color:#FFF9F2;font-size:12px;font-weight:900;box-shadow:0 5px 12px rgba(75,42,36,.18);transition:.2s}

.hero-action:hover{background:#49677F;color:white;transform:translateY(-2px)}

.hero-note{display:flex;align-items:center;gap:7px;margin-top:15px;color:#49677F;font-size:10px;font-weight:900;letter-spacing:.35px}

.hero-sparkle{position:absolute;z-index:2;color:#E7A27F;font-size:28px;pointer-events:none}.sparkle-one{top:24px;right:25px;color:#E6B64D}.sparkle-two{left:47%;top:24px;color:#D99B91;font-size:22px}

.content-layout{gap:24px;grid-template-columns:340px minmax(0,1fr)}

.form-panel{top:92px;border-radius:23px;background:linear-gradient(160deg,rgba(255,252,248,.98),rgba(242,235,228,.97));border:1px solid #D9BBA8;box-shadow:0 12px 28px rgba(75,42,36,.12)}

.form-panel:after{height:16px;margin:18px -22px -22px;background:radial-gradient(circle at 12px 0,#6F9FC6 11px,transparent 12px) 0 0/24px 16px repeat-x}

.section-kicker{padding:7px 12px;background:#4B2A24;color:#FFF9F2;border-radius:999px;font-size:10px}

.form-panel h2,.list-heading h2{font-size:24px}

.form-control{border-radius:13px;background:#FFFCF8;border-color:#D8BDAE;min-height:46px}

textarea.form-control{min-height:130px}

.btn-primary-custom{border-radius:999px;background:linear-gradient(135deg,#4B2A24,#65483F);padding:11px 19px}

.list-heading{margin-bottom:17px}

.list-heading h2{font-size:26px}

.category-grid{gap:17px}

.category-card{padding:21px;border-radius:22px;border:1px solid #D8BDAE;background:linear-gradient(145deg,rgba(255,252,248,.98),rgba(247,250,252,.97));box-shadow:0 8px 20px rgba(75,42,36,.09)}

.category-card:before{height:7px;background:repeating-linear-gradient(90deg,#4B2A24 0 38px,#6F9FC6 38px 76px,#A9C7DE 76px 114px);border-radius:22px 22px 0 0}

.category-card-top{padding-bottom:16px;border-bottom:2px solid #E9D8CC}

.category-symbol{width:54px;height:54px;flex-basis:54px;border-radius:18px;background:linear-gradient(145deg,#DCEAF5,#8FB5D3);border:1px solid #91B3CE;color:#244C69;font-size:22px}

.category-name{font-size:16px}

.category-description{font-size:12px;min-height:62px}

.usage-chip{padding:12px;border-radius:14px;background:linear-gradient(135deg,#E2EFF8,#C9DFEF);border-color:#B2CDE1}

.usage-chip.provider{background:linear-gradient(135deg,#F5E7DC,#EBD3C1);border-color:#D9BBA8}

.usage-chip span{font-size:9px;opacity:1}.usage-chip strong{font-size:14px}

.btn-edit,.btn-delete,.btn-in-use{min-height:35px;padding:8px 13px;border-radius:999px;font-size:10px}

.btn-edit{background:#4B2A24;color:#FFF9F2}.btn-edit:hover{background:#49677F;color:#fff}

.btn-delete{background:#EBC8C1;color:#783C35}.btn-in-use{background:#DCEAF5;color:#355B78}

.count-pill{padding:9px 14px;border-radius:999px;background:#DCEAF5;border:1px solid #A9C7DE;color:#294F6C}

.provider-dashboard-footer{background:rgba(244,238,231,.88)}

@media(max-width:900px){.announcement-bar{justify-content:center;flex-wrap:wrap}.announcement-bar span:last-child{display:none}.hero-panel{grid-template-columns:1fr}.hero-photo{min-height:250px}.hero-copy{padding:30px}.sparkle-two{left:auto;right:25px}.content-layout{grid-template-columns:1fr}.form-panel{position:relative;top:auto}}

@media(max-width:600px){.announcement-bar span:nth-child(2){display:none}.admin-topbar{min-height:auto}.page-shell{padding-top:48px}.hero-photo{min-height:210px;border-width:8px}.hero-copy{padding:25px 22px}.hero-copy h1{font-size:31px}.hero-panel{margin-bottom:28px;border-radius:20px}.category-grid{grid-template-columns:1fr}.category-card{padding:17px}}





/* Remove the scalloped navigation trim and full-page background photo. */

.admin-topbar::after {

    display: none !important;

    content: none !important;

}

body {

    background-image: none !important;

    background-color: #F4EEE7 !important;

    background-attachment: scroll !important;

}




/* Continuous slow right-to-left announcement marquee */
.announcement-bar{
    display:block;
    position:relative;
    width:100%;
    height:36px;
    min-height:36px;
    padding:0;
    overflow:hidden;
    white-space:nowrap;
    background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F);
    color:#FFF9F2;
    font-family:'Nunito',sans-serif;
    font-size:10px;
    font-weight:800;
    letter-spacing:.25px;
}
.announcement-track{
    display:flex;
    width:max-content;
    height:36px;
    animation:category-announcement-marquee 36s linear infinite;
    will-change:transform;
}
.announcement-group{
    display:flex;
    flex:0 0 100vw;
    width:100vw;
    height:36px;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    padding:0 5.5%;
}
.announcement-group span{
    display:flex;
    flex:0 0 auto;
    align-items:center;
    gap:8px;
    white-space:nowrap;
}
.announcement-group i{
    color:#DCEAF5;
    font-size:13px;
}
@keyframes category-announcement-marquee{
    from{transform:translateX(0)}
    to{transform:translateX(-50%)}
}
@media(max-width:900px){
    .announcement-group{justify-content:center;gap:16px}
    .announcement-group span:last-child{display:none}
}
@media(max-width:600px){
    .announcement-group{justify-content:center;padding:0 14px}
    .announcement-group span:nth-child(2){display:none}
}



/* Compact administrator navigation, matched to the Dashboard page */
.admin-topbar{
    min-height:57px !important;
    padding:7px 4.5% !important;
    gap:24px !important;
}
.admin-brand span{font-size:31px !important;line-height:1 !important;}
.admin-brand i{font-size:19px !important;}
.admin-navlinks a{font-size:9px !important;line-height:1.2 !important;}
.admin-navlinks a.active:after{
    height:2px !important;
    bottom:-8px !important;
    border-radius:0 !important;
}
.admin-navright{gap:9px !important;}
.admin-navright a{
    width:31px !important;
    height:31px !important;
    min-width:31px !important;
}
.admin-navright a i{font-size:15px !important;}
@media(max-width:850px){
    .admin-topbar{min-height:auto !important;padding:11px 18px !important;gap:12px !important;}
}

/* Manage Categories redesign */
body {
    background: #f4eee7 !important;
    background-image: none !important;
    color: #65483f !important;
}
.page-shell {
    width: min(1440px, 92%) !important;
    max-width: 1440px !important;
    padding: 34px 0 56px !important;
}
.hero-panel {
    position: relative !important;
    display: block !important;
    min-height: 0 !important;
    margin: 0 0 28px !important;
    overflow: hidden !important;
    border: 0 !important;
    border-radius: 18px !important;
    background: linear-gradient(112deg, #4b2a24 0%, #65483f 62%, #49677f 125%) !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.13) !important;
}
.hero-panel::before {
    content: "";
    position: absolute;
    top: -118px;
    right: 10%;
    width: 300px;
    height: 300px;
    border: 1px solid rgba(255,249,242,.16);
    border-radius: 50%;
    box-shadow: 0 0 0 28px rgba(255,249,242,.035), 0 0 0 58px rgba(255,249,242,.025);
    pointer-events: none;
}
.hero-photo { display: none !important; }
.hero-copy {
    position: relative !important;
    z-index: 1 !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: center !important;
    width: min(760px, 100%) !important;
    min-height: 260px !important;
    padding: 34px clamp(24px, 5vw, 66px) !important;
    background: transparent !important;
}
.hero-copy .eyebrow {
    margin-bottom: 13px !important;
    color: #dceaf5 !important;
    font-size: 9px !important;
    letter-spacing: 1.7px !important;
}
.hero-copy .eyebrow::before { background: #e7c9c5 !important; }
.hero-copy h1 {
    max-width: 660px !important;
    margin: 0 !important;
    color: #fff9f2 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: clamp(30px, 3.5vw, 44px) !important;
    font-weight: 600 !important;
    line-height: 1.12 !important;
    letter-spacing: -.55px !important;
}
.hero-copy h1 i {
    display: inline-grid !important;
    place-items: center !important;
    width: 40px !important;
    height: 40px !important;
    margin-right: 8px !important;
    border: 1px solid rgba(220,234,245,.25) !important;
    border-radius: 12px !important;
    background: rgba(220,234,245,.15) !important;
    color: #dceaf5 !important;
    font-size: 19px !important;
    vertical-align: 4px !important;
}
.hero-copy p {
    max-width: 540px !important;
    margin: 12px 0 18px !important;
    color: rgba(255,249,242,.82) !important;
    font-size: 12px !important;
    line-height: 1.7 !important;
}
.hero-action {
    min-height: 42px !important;
    padding: 11px 17px !important;
    border: 1px solid rgba(255,249,242,.22) !important;
    border-radius: 10px !important;
    background: #fff9f2 !important;
    color: #4b2a24 !important;
    box-shadow: none !important;
}
.hero-action:hover { background: #dceaf5 !important; color: #294f6c !important; }
.hero-note { color: #dceaf5 !important; }
.hero-sparkle { display: none !important; }
.alert {
    margin-bottom: 20px !important;
    border: 1px solid rgba(75,42,36,.08) !important;
    border-radius: 10px !important;
    box-shadow: 0 4px 14px rgba(75,42,36,.05) !important;
}
.content-layout {
    grid-template-columns: minmax(285px, 340px) minmax(0, 1fr) !important;
    gap: 22px !important;
    align-items: start !important;
}
.form-panel {
    top: 78px !important;
    padding: 22px !important;
    border: 1px solid #e3d5cc !important;
    border-radius: 14px !important;
    background: #fffcf8 !important;
    box-shadow: 0 8px 22px rgba(75,42,36,.06) !important;
}
.form-panel::before,
.form-panel::after { display: none !important; }
.section-kicker {
    display: inline-flex !important;
    margin-bottom: 10px !important;
    padding: 6px 9px !important;
    border-radius: 6px !important;
    background: #eaf0f4 !important;
    color: #49677f !important;
    font-size: 9px !important;
    letter-spacing: .8px !important;
}
.form-panel h2,
.list-heading h2 {
    color: #4b2a24 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: 22px !important;
    font-weight: 600 !important;
    letter-spacing: -.25px !important;
}
.form-panel > p,
.list-heading p { color: #88756e !important; font-size: 11px !important; line-height: 1.65 !important; }
.form-label { color: #4b2a24 !important; font-size: 10px !important; }
.form-control {
    min-height: 42px !important;
    padding: 10px 12px !important;
    border: 1px solid #e3d5cc !important;
    border-radius: 8px !important;
    background: #fff !important;
    color: #4b2a24 !important;
    font-size: 12px !important;
}
textarea.form-control { min-height: 112px !important; }
.form-control:focus {
    border-color: #7892a8 !important;
    box-shadow: 0 0 0 3px rgba(120,146,168,.15) !important;
}
.btn-primary-custom,
.btn-cancel {
    min-height: 39px !important;
    padding: 9px 13px !important;
    border-radius: 8px !important;
    font-size: 10px !important;
}
.btn-primary-custom { background: #4b2a24 !important; color: #fff9f2 !important; }
.btn-primary-custom:hover { background: #49677f !important; }
.btn-cancel { border: 1px solid #e3d5cc !important; background: #eaf0f4 !important; color: #49677f !important; }
.form-tip {
    margin-top: 15px !important;
    padding-top: 13px !important;
    border-top: 1px solid #eee5de !important;
    color: #88756e !important;
    font-size: 10px !important;
}
.list-heading {
    align-items: center !important;
    margin: 0 0 14px !important;
    padding: 17px 18px !important;
    border: 1px solid #e3d5cc !important;
    border-radius: 12px !important;
    background: #fffcf8 !important;
}
.list-heading h2 { font-size: 20px !important; }
.list-heading p { margin-bottom: 0 !important; }
.count-pill {
    padding: 7px 10px !important;
    border: 1px solid #d6e2ea !important;
    border-radius: 7px !important;
    background: #eaf0f4 !important;
    color: #49677f !important;
    font-size: 9px !important;
}
.category-grid { grid-template-columns: repeat(2, minmax(0,1fr)) !important; gap: 12px !important; }
.category-card {
    min-height: 250px !important;
    padding: 17px !important;
    border: 1px solid #e3d5cc !important;
    border-radius: 12px !important;
    background: #fffcf8 !important;
    box-shadow: 0 5px 15px rgba(75,42,36,.045) !important;
}
.category-card::before { display: none !important; }
.category-card::after { top: -45px !important; right: -45px !important; opacity: .65 !important; }
.category-card:hover {
    transform: translateY(-2px) !important;
    border-color: #c8d9e8 !important;
    box-shadow: 0 9px 20px rgba(75,42,36,.08) !important;
}
.category-card-top { gap: 10px !important; padding-bottom: 12px !important; border-bottom: 1px solid #eee5de !important; }
.category-symbol {
    width: 42px !important;
    height: 42px !important;
    flex-basis: 42px !important;
    border: 1px solid #d6e2ea !important;
    border-radius: 10px !important;
    background: #eaf0f4 !important;
    color: #49677f !important;
    font-size: 18px !important;
    box-shadow: none !important;
}
.category-id { color: #88756e !important; font-size: 8px !important; letter-spacing: .7px !important; }
.category-name { color: #4b2a24 !important; font-size: 14px !important; line-height: 1.35 !important; }
.category-description {
    min-height: 54px !important;
    padding: 11px 0 !important;
    color: #78645b !important;
    font-size: 10px !important;
    line-height: 1.6 !important;
}
.usage-row { gap: 7px !important; margin-bottom: 11px !important; }
.usage-chip {
    gap: 7px !important;
    padding: 8px !important;
    border: 1px solid #e2eaf0 !important;
    border-radius: 8px !important;
    background: #f1f5f8 !important;
    color: #49677f !important;
}
.usage-chip.provider { border-color: #eee3da !important; background: #f8f1eb !important; color: #65483f !important; }
.usage-chip i { font-size: 13px !important; }
.usage-chip span { font-size: 7px !important; }
.usage-chip strong { font-size: 11px !important; }
.card-actions { gap: 6px !important; padding-top: 10px !important; border-top: 1px solid #eee5de !important; }
.card-actions form { margin: 0 !important; }
.btn-edit,
.btn-delete,
.btn-in-use {
    min-height: 31px !important;
    padding: 7px 10px !important;
    border-radius: 7px !important;
    font-size: 9px !important;
}
.btn-edit { background: #eaf0f4 !important; color: #49677f !important; }
.btn-edit:hover { background: #d6e2ea !important; color: #294f6c !important; }
.btn-delete { background: #f4e1de !important; color: #914e48 !important; }
.btn-in-use { background: #f3f0eb !important; color: #786b63 !important; }
.empty-state { padding: 48px 18px !important; border-color: #c8d9e8 !important; border-radius: 12px !important; background: #fffcf8 !important; }
.empty-state i { color: #7892a8 !important; }
.empty-state strong { color: #4b2a24 !important; }
.empty-state p { color: #88756e !important; }
.provider-dashboard-footer {
    width: min(1440px, 92%) !important;
    max-width: 1440px !important;
    padding: 17px 12px 20px !important;
    border-color: #e3d5cc !important;
    background: transparent !important;
    color: #88756e !important;
}
@media (max-width: 900px) {
    .content-layout { grid-template-columns: 1fr !important; }
    .form-panel { position: static !important; }
    .hero-copy { min-height: 240px !important; }
}
@media (max-width: 650px) {
    .page-shell { width: 92% !important; padding-top: 25px !important; }
    .hero-panel { margin-bottom: 20px !important; border-radius: 14px !important; }
    .hero-copy { min-height: 0 !important; padding: 25px 20px !important; }
    .hero-copy h1 { font-size: 30px !important; }
    .hero-copy h1 i { width: 34px !important; height: 34px !important; font-size: 16px !important; }
    .list-heading { align-items: flex-start !important; padding: 14px !important; }
    .list-heading h2 { font-size: 18px !important; }
    .category-grid { grid-template-columns: 1fr !important; }
    .category-card { min-height: 0 !important; }
}

/* Compact category page introduction */
.hero-panel {
    min-height: 0 !important;
    margin-bottom: 21px !important;
    border-radius: 14px !important;
}
.hero-panel::before {
    top: -135px !important;
    right: 5% !important;
    width: 240px !important;
    height: 240px !important;
    opacity: .65 !important;
}
.hero-copy {
    width: 100% !important;
    min-height: 0 !important;
    padding: 20px 30px 22px !important;
}
.hero-copy .eyebrow { margin-bottom: 7px !important; }
.hero-copy h1 {
    max-width: 100% !important;
    font-size: clamp(25px, 2.6vw, 34px) !important;
    line-height: 1.08 !important;
}
.hero-copy h1 br { display: none !important; }
.hero-copy h1 i {
    width: 34px !important;
    height: 34px !important;
    margin-right: 7px !important;
    border-radius: 10px !important;
    font-size: 16px !important;
}
.hero-copy p {
    max-width: 780px !important;
    margin: 6px 0 11px !important;
    font-size: 11px !important;
    line-height: 1.5 !important;
}
.hero-action { min-height: 36px !important; padding: 8px 13px !important; font-size: 10px !important; }
.hero-note {
    position: absolute !important;
    right: 30px !important;
    bottom: 24px !important;
    margin: 0 !important;
    padding: 8px 10px !important;
    border: 1px solid rgba(220,234,245,.2) !important;
    border-radius: 8px !important;
    background: rgba(255,249,242,.08) !important;
    font-size: 9px !important;
}
@media (max-width: 650px) {
    .hero-panel { margin-bottom: 17px !important; }
    .hero-copy { padding: 19px 18px !important; }
    .hero-copy h1 { font-size: 27px !important; }
    .hero-copy p { max-width: 100% !important; }
    .hero-note {
        position: static !important;
        width: fit-content !important;
        margin-top: 9px !important;
    }
}

</style>


<style id="manage-categories-refined-redesign">
/* Refined EaseHome palette: deep teal, sage, warm ivory and muted rose */
:root {
    --cat-ink: #3F302C;
    --cat-brown: #563B35;
    --cat-muted: #82736D;
    --cat-cream: #F5F1EB;
    --cat-paper: #FFFDFA;
    --cat-line: #E5DCD3;
    --cat-blue: #587D91;
    --cat-blue-pale: #EAF1F3;
    --cat-sage: #DDE8DC;
    --cat-sage-ink: #526B52;
    --cat-rose: #F2E2DE;
    --cat-rose-ink: #8A514A;
}
body {
    background:
        radial-gradient(ellipse 42% 38% at 0% 0%, rgba(202,220,222,.48), transparent 72%),
        radial-gradient(ellipse 40% 36% at 100% 8%, rgba(232,210,203,.42), transparent 72%),
        var(--cat-cream) !important;
    color: var(--cat-brown) !important;
}
.admin-topbar {
    background: rgba(255,253,250,.97) !important;
    border-bottom: 1px solid var(--cat-line) !important;
    box-shadow: 0 4px 18px rgba(63,48,44,.045) !important;
}
.admin-navlinks a:hover,
.admin-navlinks a.active { color: var(--cat-blue) !important; }
.admin-navlinks a.active:after { background: var(--cat-blue) !important; }
.admin-navright a {
    background: var(--cat-blue-pale) !important;
    color: var(--cat-blue) !important;
}
.admin-navright a:hover { background: var(--cat-sage) !important; color: var(--cat-sage-ink) !important; }

.page-shell {
    width: min(1420px, 92%) !important;
    padding: 34px 0 52px !important;
}
.hero-panel {
    margin: 0 0 26px !important;
    border: 1px solid rgba(88,125,145,.16) !important;
    border-radius: 20px !important;
    background: linear-gradient(112deg, #354F59 0%, #496B78 58%, #78918D 120%) !important;
    box-shadow: 0 13px 30px rgba(52,77,85,.13) !important;
}
.hero-panel::before {
    top: -145px !important;
    right: 8% !important;
    width: 310px !important;
    height: 310px !important;
    border-color: rgba(255,253,250,.18) !important;
    box-shadow: 0 0 0 28px rgba(255,253,250,.035), 0 0 0 58px rgba(255,253,250,.025) !important;
}
.hero-copy {
    min-height: 0 !important;
    padding: 28px 36px 30px !important;
}
.hero-copy .eyebrow { color: #DCE8E4 !important; }
.hero-copy .eyebrow::before { background: #D8B7A9 !important; }
.hero-copy h1 {
    color: #FFFDFA !important;
    font-size: clamp(27px, 3vw, 38px) !important;
}
.hero-copy h1 i {
    background: rgba(221,232,220,.15) !important;
    border: 1px solid rgba(221,232,220,.25) !important;
    color: #DDE8DC !important;
}
.hero-copy p { color: rgba(255,253,250,.82) !important; }
.hero-action {
    background: #FFFDFA !important;
    color: #3F5963 !important;
    border-radius: 9px !important;
    box-shadow: 0 4px 12px rgba(25,45,52,.12) !important;
}
.hero-action:hover { background: #DDE8DC !important; color: #405B47 !important; }
.hero-note {
    color: #E1ECE6 !important;
    border-color: rgba(255,253,250,.2) !important;
}
.alert { border-radius: 12px !important; }
.alert-success { background: var(--cat-sage) !important; color: var(--cat-sage-ink) !important; }
.alert-danger { background: var(--cat-rose) !important; color: var(--cat-rose-ink) !important; }
.alert-warning { background: #F3EBD9 !important; color: #78623B !important; }

.content-layout {
    grid-template-columns: minmax(285px, 330px) minmax(0,1fr) !important;
    gap: 21px !important;
}
.form-panel {
    padding: 23px !important;
    border: 1px solid var(--cat-line) !important;
    border-radius: 16px !important;
    background: var(--cat-paper) !important;
    box-shadow: 0 8px 22px rgba(63,48,44,.055) !important;
}
.form-panel::before, .form-panel::after { display: none !important; }
.section-kicker {
    padding: 6px 10px !important;
    border-radius: 7px !important;
    background: var(--cat-blue-pale) !important;
    color: var(--cat-blue) !important;
}
.form-panel h2, .list-heading h2 {
    color: var(--cat-ink) !important;
    font-family: 'Playfair Display', Georgia, serif !important;
}
.form-panel > p, .list-heading p { color: var(--cat-muted) !important; }
.form-label { color: var(--cat-ink) !important; }
.form-control {
    border: 1px solid #DED6CE !important;
    border-radius: 9px !important;
    background: #FFFEFC !important;
    color: var(--cat-ink) !important;
}
.form-control:focus {
    border-color: var(--cat-blue) !important;
    box-shadow: 0 0 0 3px rgba(88,125,145,.14) !important;
}
.btn-primary-custom {
    background: var(--cat-blue) !important;
    color: #fff !important;
    border-radius: 9px !important;
    box-shadow: 0 4px 10px rgba(88,125,145,.15) !important;
}
.btn-primary-custom:hover { background: #426474 !important; color: #fff !important; }
.btn-cancel {
    border-color: var(--cat-line) !important;
    background: #F1F4F2 !important;
    color: #5F7669 !important;
}
.form-tip {
    border-color: #EAE3DC !important;
    color: var(--cat-muted) !important;
}
.form-tip i { color: var(--cat-blue) !important; }

.list-heading {
    padding: 15px 17px !important;
    border: 1px solid var(--cat-line) !important;
    border-radius: 13px !important;
    background: rgba(255,253,250,.92) !important;
    box-shadow: 0 5px 15px rgba(63,48,44,.035) !important;
}
.count-pill {
    border: 1px solid #D6E2E4 !important;
    border-radius: 8px !important;
    background: var(--cat-blue-pale) !important;
    color: #4C7180 !important;
}
.category-grid { gap: 14px !important; }
.category-card {
    min-height: 245px !important;
    padding: 18px !important;
    border: 1px solid var(--cat-line) !important;
    border-radius: 15px !important;
    background: var(--cat-paper) !important;
    box-shadow: 0 6px 17px rgba(63,48,44,.045) !important;
}
.category-card::before { display: block !important; height: 4px !important; background: linear-gradient(90deg,#587D91,#91AAA0,#D8B7A9) !important; }
.category-card::after { border-color: rgba(88,125,145,.13) !important; }
.category-card:hover {
    transform: translateY(-3px) !important;
    border-color: #C7D7D8 !important;
    box-shadow: 0 11px 23px rgba(63,48,44,.075) !important;
}
.category-card-top { border-color: #EEE7E0 !important; }
.category-symbol {
    border: 1px solid #D5E1E2 !important;
    border-radius: 12px !important;
    background: linear-gradient(145deg,#EDF3F2,#DDE8DC) !important;
    color: #587D75 !important;
    box-shadow: none !important;
}
.category-id { color: #81918D !important; }
.category-name { color: var(--cat-ink) !important; }
.category-description { color: var(--cat-muted) !important; }
.usage-chip {
    border: 1px solid #DCE6E6 !important;
    border-radius: 9px !important;
    background: #EDF3F4 !important;
    color: #527485 !important;
}
.usage-chip.provider {
    border-color: #E5DED4 !important;
    background: #F4F0E9 !important;
    color: #79695D !important;
}
.card-actions { border-color: #EEE7E0 !important; }
.btn-edit, .btn-delete, .btn-in-use { border-radius: 8px !important; }
.btn-edit { background: var(--cat-sage) !important; color: #4F694F !important; }
.btn-edit:hover { background: #C9DCC8 !important; color: #3F5940 !important; }
.btn-delete { background: var(--cat-rose) !important; color: var(--cat-rose-ink) !important; }
.btn-delete:hover { background: #E9C9C3 !important; color: #743F39 !important; }
.btn-in-use { background: #F0EFEB !important; color: #766E65 !important; }
.empty-state {
    border-color: #C8D9D9 !important;
    border-radius: 14px !important;
    background: var(--cat-paper) !important;
}
.empty-state i { color: var(--cat-blue) !important; }
.empty-state strong { color: var(--cat-ink) !important; }
.empty-state p { color: var(--cat-muted) !important; }

.provider-dashboard-footer {
    width: 91.5% !important;
    max-width: 1500px !important;
    margin: 0 auto !important;
    padding: 11px 12px 8px !important;
    border-top: 1px solid var(--cat-line) !important;
    background: transparent !important;
    color: var(--cat-brown) !important;
    font-size: 9px !important;
    letter-spacing: 1.15px !important;
    line-height: normal !important;
    text-align: center !important;
}
@media (max-width: 900px) {
    .content-layout { grid-template-columns: 1fr !important; }
    .form-panel { position: static !important; }
}
@media (max-width: 650px) {
    .page-shell { width: 92% !important; padding-top: 24px !important; padding-bottom: 38px !important; }
    .hero-panel { margin-bottom: 19px !important; }
    .hero-copy { padding: 23px 20px !important; }
    .hero-copy h1 { font-size: 28px !important; }
    .hero-note { position: static !important; width: fit-content !important; margin-top: 10px !important; }
    .form-panel { padding: 18px !important; }
    .list-heading { align-items: flex-start !important; }
    .category-grid { grid-template-columns: 1fr !important; }
    .category-card { min-height: 0 !important; }
    .provider-dashboard-footer { width: 92% !important; }
}
</style>


<style id="manage-categories-distinct-workbench-design">
/* A distinct visual identity for Manage Categories: botanical workbench */
:root {
    --cat-forest: #29483F;
    --cat-forest-deep: #203A33;
    --cat-clay: #B86F58;
    --cat-sand: #F3EBDD;
    --cat-paper: #FFFEFA;
    --cat-sage: #DCE7D8;
    --cat-ink: #34443D;
    --cat-muted: #7D887E;
    --cat-line: #DCE1D7;
}
body {
    background: #F1F2EA !important;
    color: var(--cat-ink) !important;
}
.announcement-bar {
    background: var(--cat-forest) !important;
    color: #F8F4E9 !important;
}
.announcement-group i { color: #D8B18B !important; }
.admin-topbar {
    background: #FFFEFA !important;
    border-bottom: 1px solid #DDE2D8 !important;
    box-shadow: 0 3px 12px rgba(41,72,63,.045) !important;
}
.admin-brand, .admin-brand span, .admin-brand i { color: var(--cat-forest) !important; }
.admin-navlinks a { color: #53645A !important; }
.admin-navlinks a:hover, .admin-navlinks a.active { color: var(--cat-clay) !important; }
.admin-navlinks a.active:after { background: var(--cat-clay) !important; }
.admin-navright a {
    background: #E8EDE4 !important;
    color: var(--cat-forest) !important;
}
.admin-navright a:hover { background: #D8E3D5 !important; }

/* Replace the repeated oversized banner with a compact editorial page heading. */
.page-shell {
    width: min(1420px, 92%) !important;
    padding: 35px 0 26px !important;
}
.hero-panel {
    display: block !important;
    min-height: 0 !important;
    margin: 0 0 27px !important;
    padding: 0 !important;
    overflow: visible !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: transparent !important;
    box-shadow: none !important;
}
.hero-panel::before { display: none !important; }
.hero-copy {
    width: 100% !important;
    min-height: 0 !important;
    display: grid !important;
    grid-template-columns: minmax(0,1fr) auto !important;
    grid-template-areas:
        "eyebrow note"
        "heading note"
        "description action" !important;
    align-items: center !important;
    column-gap: 28px !important;
    row-gap: 5px !important;
    padding: 5px 0 22px !important;
    border-bottom: 1px solid #D8DED3 !important;
    background: transparent !important;
}
.hero-copy .eyebrow {
    grid-area: eyebrow !important;
    margin: 0 0 5px !important;
    color: var(--cat-clay) !important;
    font-size: 9px !important;
    letter-spacing: 2px !important;
}
.hero-copy .eyebrow::before {
    width: 25px !important;
    height: 2px !important;
    background: var(--cat-clay) !important;
}
.hero-copy h1 {
    grid-area: heading !important;
    max-width: 800px !important;
    margin: 0 !important;
    color: var(--cat-forest) !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: clamp(29px, 3vw, 40px) !important;
    line-height: 1.12 !important;
    font-weight: 600 !important;
}
.hero-copy h1 br { display: none !important; }
.hero-copy h1 i {
    width: 39px !important;
    height: 39px !important;
    margin-right: 10px !important;
    border: 0 !important;
    border-radius: 11px !important;
    background: #E1E9DC !important;
    color: var(--cat-forest) !important;
    box-shadow: none !important;
}
.hero-copy p {
    grid-area: description !important;
    max-width: 650px !important;
    margin: 5px 0 0 !important;
    color: #758078 !important;
    font-size: 12px !important;
    line-height: 1.65 !important;
}
.hero-action {
    grid-area: action !important;
    justify-self: end !important;
    min-height: 40px !important;
    padding: 10px 17px !important;
    border-radius: 7px !important;
    background: var(--cat-clay) !important;
    color: #FFFEFA !important;
    box-shadow: 0 5px 12px rgba(184,111,88,.16) !important;
    font-size: 10px !important;
}
.hero-action:hover {
    background: var(--cat-forest) !important;
    color: white !important;
    transform: translateY(-1px) !important;
}
.hero-note {
    grid-area: note !important;
    position: static !important;
    align-self: center !important;
    margin: 0 !important;
    padding: 10px 13px !important;
    border: 1px solid #DCE4D8 !important;
    border-radius: 7px !important;
    background: #E8EEE4 !important;
    color: var(--cat-forest) !important;
    font-size: 9px !important;
}
.hero-sparkle { display: none !important; }

/* Category editor becomes a grounded forest-green workbench panel. */
.content-layout {
    grid-template-columns: minmax(285px, 330px) minmax(0,1fr) !important;
    gap: 25px !important;
    align-items: start !important;
}
.form-panel {
    position: sticky !important;
    top: 78px !important;
    padding: 23px !important;
    border: 0 !important;
    border-radius: 12px !important;
    background: var(--cat-forest) !important;
    box-shadow: 0 12px 25px rgba(32,58,51,.13) !important;
}
.form-panel h2 { color: #FFFDF6 !important; font-size: 23px !important; }
.form-panel > p { color: rgba(255,253,246,.72) !important; font-size: 11px !important; }
.section-kicker {
    padding: 6px 9px !important;
    border-radius: 5px !important;
    background: rgba(255,255,255,.12) !important;
    color: #E8C6A8 !important;
    letter-spacing: 1px !important;
}
.form-label { color: #F8F4E9 !important; }
.form-control {
    min-height: 43px !important;
    border: 1px solid rgba(255,255,255,.2) !important;
    border-radius: 7px !important;
    background: #FFFEFA !important;
    color: #34443D !important;
}
textarea.form-control { min-height: 120px !important; }
.form-control:focus {
    border-color: #D9A58C !important;
    box-shadow: 0 0 0 3px rgba(217,165,140,.18) !important;
}
.form-tip {
    border-top: 1px solid rgba(255,255,255,.18) !important;
    color: rgba(255,253,246,.7) !important;
}
.form-tip i { color: #E8C6A8 !important; }
.btn-primary-custom {
    border-radius: 7px !important;
    background: var(--cat-clay) !important;
    color: #fff !important;
}
.btn-primary-custom:hover { background: #CC866D !important; }
.btn-cancel {
    border: 1px solid rgba(255,255,255,.2) !important;
    background: rgba(255,255,255,.1) !important;
    color: #FFFDF6 !important;
}

/* Directory cards use a botanical catalogue treatment, not the other admin pages' cards. */
.list-heading {
    margin: 0 0 15px !important;
    padding: 0 0 13px !important;
    border: 0 !important;
    border-bottom: 1px solid #D8DED3 !important;
    border-radius: 0 !important;
    background: transparent !important;
}
.list-heading h2 {
    color: var(--cat-forest) !important;
    font-size: 24px !important;
}
.list-heading p { color: #7D887E !important; }
.count-pill {
    border: 1px solid #D5DFD1 !important;
    border-radius: 6px !important;
    background: #E5ECE1 !important;
    color: var(--cat-forest) !important;
}
.category-grid {
    grid-template-columns: repeat(2,minmax(0,1fr)) !important;
    gap: 14px !important;
}
.category-card {
    min-height: 0 !important;
    padding: 18px !important;
    border: 1px solid #DCE1D7 !important;
    border-left: 4px solid #78927B !important;
    border-radius: 10px !important;
    background: #FFFEFA !important;
    box-shadow: 0 4px 13px rgba(41,72,63,.045) !important;
}
.category-card:nth-child(4n+2) { border-left-color: #C1846C !important; }
.category-card:nth-child(4n+3) { border-left-color: #9CA987 !important; }
.category-card:nth-child(4n+4) { border-left-color: #C5A46F !important; }
.category-card::before { display: none !important; }
.category-card::after { opacity: .35 !important; border-color: rgba(120,146,123,.22) !important; }
.category-card:hover {
    transform: translateY(-2px) !important;
    border-top-color: #DCE1D7 !important;
    box-shadow: 0 9px 19px rgba(41,72,63,.08) !important;
}
.category-card-top { border-bottom: 1px solid #E8EAE2 !important; }
.category-symbol {
    width: 43px !important;
    height: 43px !important;
    flex-basis: 43px !important;
    border: 0 !important;
    border-radius: 11px !important;
    background: #E7EDE2 !important;
    color: var(--cat-forest) !important;
    box-shadow: none !important;
}
.category-card:nth-child(4n+2) .category-symbol { background: #F4E7E0 !important; color: #9D5F4A !important; }
.category-card:nth-child(4n+3) .category-symbol { background: #EDF0E5 !important; color: #657653 !important; }
.category-card:nth-child(4n+4) .category-symbol { background: #F3EEDC !important; color: #8B713F !important; }
.category-id { color: #9A8C7C !important; }
.category-name { color: var(--cat-forest) !important; font-size: 15px !important; }
.category-description { color: #788078 !important; font-size: 10px !important; }
.usage-chip {
    border: 1px solid #E0E7DC !important;
    border-radius: 7px !important;
    background: #F0F4ED !important;
    color: #49644D !important;
}
.usage-chip.provider {
    border-color: #E9DDD2 !important;
    background: #F7F0E9 !important;
    color: #805A48 !important;
}
.btn-edit {
    border-radius: 6px !important;
    background: #E5ECE1 !important;
    color: #365443 !important;
}
.btn-edit:hover { background: #D4E1D0 !important; color: #29483F !important; }
.btn-delete {
    border-radius: 6px !important;
    background: #F4E3DC !important;
    color: #995B4B !important;
}
.btn-delete:hover { background: #EBCFC4 !important; color: #7D4538 !important; }
.btn-in-use {
    border-radius: 6px !important;
    background: #EEEFE9 !important;
    color: #788078 !important;
}
.empty-state {
    border: 1px dashed #BFCDBB !important;
    border-radius: 10px !important;
    background: #FFFEFA !important;
}
.empty-state i { color: #78927B !important; }
.empty-state strong { color: var(--cat-forest) !important; }
.provider-dashboard-footer {
    width: 91.5% !important;
    max-width: 1500px !important;
    margin: 24px auto 0 !important;
    padding: 13px 12px 15px !important;
    border-top: 1px solid #DCE1D7 !important;
    background: transparent !important;
    color: #7D887E !important;
    font-size: 9px !important;
    letter-spacing: 1.15px !important;
    text-align: center !important;
}
@media (max-width: 900px) {
    .content-layout { grid-template-columns: 1fr !important; }
    .form-panel { position: static !important; }
}
@media (max-width: 650px) {
    .page-shell { width: 92% !important; padding-top: 25px !important; }
    .hero-copy {
        display: flex !important;
        align-items: flex-start !important;
        gap: 8px !important;
        padding-bottom: 17px !important;
    }
    .hero-copy .eyebrow, .hero-copy h1, .hero-copy p { width: 100% !important; }
    .hero-copy h1 { font-size: 28px !important; }
    .hero-note { align-self: flex-start !important; }
    .hero-action { justify-self: start !important; }
    .category-grid { grid-template-columns: 1fr !important; }
    .form-panel { padding: 19px !important; }
}
</style>


<style id="manage-categories-dashboard-palette">
/* Dashboard palette: warm brown, muted blue and dusty pink */
:root {
    --cat-forest: #4B2A24;
    --cat-forest-deep: #3D211C;
    --cat-clay: #49677F;
    --cat-sand: #F4EEE7;
    --cat-paper: #FFFCF8;
    --cat-sage: #E7C9C5;
    --cat-ink: #65483F;
    --cat-muted: #88756E;
    --cat-line: #E3D5CC;
}
body {
    background: #F4EEE7 !important;
    color: #65483F !important;
}
.announcement-bar {
    background: linear-gradient(90deg,#4B2A24 0%,#65483F 58%,#49677F 100%) !important;
    color: #FFFCF8 !important;
}
.announcement-group i { color: #E7C9C5 !important; }
.admin-topbar {
    background: #FFFCF8 !important;
    border-bottom: 1px solid #E3D5CC !important;
}
.admin-brand, .admin-brand span, .admin-brand i { color: #4B2A24 !important; }
.admin-navlinks a { color: #4B2A24 !important; }
.admin-navlinks a:hover, .admin-navlinks a.active { color: #49677F !important; }
.admin-navlinks a.active:after { background: #E7C9C5 !important; }
.admin-navright a {
    background: #E7C9C5 !important;
    color: #4B2A24 !important;
}
.admin-navright a:hover { background: #C8D9E8 !important; color: #4B2A24 !important; }

/* Editorial heading stays unique, recoloured to the dashboard identity. */
.hero-copy { border-bottom-color: #E3D5CC !important; }
.hero-copy .eyebrow { color: #49677F !important; }
.hero-copy .eyebrow::before { background: #E7C9C5 !important; }
.hero-copy h1 { color: #4B2A24 !important; }
.hero-copy h1 i {
    background: #EAF0F4 !important;
    color: #49677F !important;
}
.hero-copy p { color: #88756E !important; }
.hero-action {
    background: #4B2A24 !important;
    color: #FFFCF8 !important;
    box-shadow: 0 5px 12px rgba(75,42,36,.14) !important;
}
.hero-action:hover { background: #49677F !important; color: #fff !important; }
.hero-note {
    border-color: #D6E2EA !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
}

/* Brown editor panel with blue and pink controls. */
.form-panel {
    background: linear-gradient(150deg,#4B2A24 0%,#65483F 100%) !important;
    box-shadow: 0 12px 25px rgba(75,42,36,.13) !important;
}
.form-panel h2 { color: #FFFCF8 !important; }
.form-panel > p { color: rgba(255,252,248,.76) !important; }
.section-kicker {
    background: rgba(200,217,232,.16) !important;
    color: #C8D9E8 !important;
}
.form-label { color: #FFFCF8 !important; }
.form-control {
    border-color: #D8C8BE !important;
    background: #FFFCF8 !important;
    color: #65483F !important;
}
.form-control:focus {
    border-color: #7892A8 !important;
    box-shadow: 0 0 0 3px rgba(120,146,168,.2) !important;
}
.form-tip { border-top-color: rgba(255,252,248,.2) !important; color: rgba(255,252,248,.75) !important; }
.form-tip i { color: #E7C9C5 !important; }
.btn-primary-custom {
    background: #7892A8 !important;
    color: #fff !important;
}
.btn-primary-custom:hover { background: #49677F !important; }
.btn-cancel {
    border-color: rgba(255,252,248,.25) !important;
    background: rgba(231,201,197,.15) !important;
    color: #FFFCF8 !important;
}

/* Category catalogue keeps its own card layout, with dashboard accents. */
.list-heading { border-bottom-color: #E3D5CC !important; }
.list-heading h2 { color: #4B2A24 !important; }
.list-heading p { color: #88756E !important; }
.count-pill {
    border-color: #C8D9E8 !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
}
.category-card {
    border-color: #E3D5CC !important;
    background: #FFFCF8 !important;
    box-shadow: 0 4px 13px rgba(75,42,36,.05) !important;
}
.category-card:nth-child(4n+1) { border-left-color: #49677F !important; }
.category-card:nth-child(4n+2) { border-left-color: #E7C9C5 !important; }
.category-card:nth-child(4n+3) { border-left-color: #7892A8 !important; }
.category-card:nth-child(4n+4) { border-left-color: #65483F !important; }
.category-card:hover { box-shadow: 0 9px 19px rgba(75,42,36,.09) !important; }
.category-card-top { border-bottom-color: #EEE5DE !important; }
.category-symbol {
    background: #EEF3F7 !important;
    color: #49677F !important;
}
.category-card:nth-child(4n+2) .category-symbol {
    background: #F5E7E5 !important;
    color: #9A625D !important;
}
.category-card:nth-child(4n+3) .category-symbol {
    background: #E7EDF2 !important;
    color: #49677F !important;
}
.category-card:nth-child(4n+4) .category-symbol {
    background: #F1E8E1 !important;
    color: #65483F !important;
}
.category-id { color: #88756E !important; }
.category-name { color: #4B2A24 !important; }
.category-description { color: #78645B !important; }
.usage-chip {
    border-color: #D6E2EA !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
}
.usage-chip.provider {
    border-color: #E7C9C5 !important;
    background: #F7ECEA !important;
    color: #65483F !important;
}
.btn-edit {
    background: #EAF0F4 !important;
    color: #49677F !important;
}
.btn-edit:hover { background: #C8D9E8 !important; color: #29485F !important; }
.btn-delete {
    background: #F4E1DE !important;
    color: #914E48 !important;
}
.btn-delete:hover { background: #E7C9C5 !important; color: #793F39 !important; }
.btn-in-use {
    background: #F0EAE4 !important;
    color: #78645B !important;
}
.empty-state {
    border-color: #C8D9E8 !important;
    background: #FFFCF8 !important;
}
.empty-state i { color: #7892A8 !important; }
.empty-state strong { color: #4B2A24 !important; }
.provider-dashboard-footer {
    border-top-color: #E3D5CC !important;
    color: #88756E !important;
    background: transparent !important;
}
</style>


<style id="manage-categories-manage-users-background">
/* Match the soft decorative background used on Manage Users */
body {
    background-color: #F4EEE7 !important;
    background-image:
        radial-gradient(ellipse at 4% 8%, rgba(231,201,197,.42) 0, rgba(231,201,197,0) 30%),
        radial-gradient(ellipse at 96% 17%, rgba(220,231,216,.52) 0, rgba(220,231,216,0) 28%),
        radial-gradient(ellipse at 2% 88%, rgba(200,217,232,.48) 0, rgba(200,217,232,0) 32%),
        radial-gradient(ellipse at 98% 92%, rgba(231,201,197,.30) 0, rgba(231,201,197,0) 30%) !important;
    background-attachment: fixed !important;
    background-repeat: no-repeat !important;
}
</style>


<style id="manage-categories-remove-ring-and-add-button">
/* Remove the decorative ring artwork and the hero's Add a Category shortcut. */
.page-shell::before,
.page-shell::after,
.hero-panel::before,
.hero-panel::after {
    display: none !important;
    content: none !important;
}
.hero-action {
    display: none !important;
}
</style>


<style id="manage-categories-professional-polish">
/* Professional, restrained admin styling while retaining the EaseHome palette. */
.page-shell {
    width: min(1460px, 93%) !important;
    padding-top: 30px !important;
    padding-bottom: 34px !important;
}
.hero-copy {
    padding: 8px 0 19px !important;
    column-gap: 24px !important;
    row-gap: 6px !important;
    border-bottom: 1px solid #DCCFC6 !important;
}
.hero-copy h1 {
    font-size: clamp(30px, 3vw, 39px) !important;
    letter-spacing: -.7px !important;
}
.hero-copy p {
    font-size: 12px !important;
    color: #786A63 !important;
}
.hero-note {
    border: 1px solid #D6E2EA !important;
    border-radius: 8px !important;
    background: #F1F5F8 !important;
    color: #49677F !important;
    font-weight: 800 !important;
}
.content-layout {
    grid-template-columns: minmax(270px, 310px) minmax(0,1fr) !important;
    gap: 24px !important;
}
.form-panel {
    top: 76px !important;
    padding: 23px !important;
    border: 1px solid #E3D5CC !important;
    border-top: 4px solid #4B2A24 !important;
    border-radius: 12px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 5px 18px rgba(75,42,36,.055) !important;
}
.form-panel h2 { color: #4B2A24 !important; font-size: 23px !important; }
.form-panel > p { color: #88756E !important; }
.section-kicker {
    padding: 0 !important;
    margin-bottom: 8px !important;
    background: transparent !important;
    color: #49677F !important;
    font-size: 9px !important;
    letter-spacing: 1.25px !important;
}
.form-label { color: #4B2A24 !important; font-size: 10px !important; }
.form-control {
    border: 1px solid #DCCFC6 !important;
    border-radius: 8px !important;
    background: #FFFFFF !important;
    color: #4B2A24 !important;
}
.form-control:focus {
    border-color: #7892A8 !important;
    box-shadow: 0 0 0 3px rgba(120,146,168,.14) !important;
}
.form-tip {
    border-top: 1px solid #E8DED6 !important;
    color: #88756E !important;
}
.form-tip i { color: #49677F !important; }
.btn-primary-custom {
    min-height: 39px !important;
    border-radius: 8px !important;
    background: #4B2A24 !important;
    color: #FFFCF8 !important;
    box-shadow: none !important;
}
.btn-primary-custom:hover { background: #49677F !important; }
.btn-cancel {
    border: 1px solid #D6E2EA !important;
    border-radius: 8px !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
}
.list-heading {
    margin-bottom: 14px !important;
    padding: 0 0 13px !important;
    border-bottom: 1px solid #E3D5CC !important;
}
.list-heading h2 {
    color: #4B2A24 !important;
    font-size: 23px !important;
}
.list-heading p { margin-top: 4px !important; color: #88756E !important; }
.count-pill {
    padding: 7px 11px !important;
    border: 1px solid #D6E2EA !important;
    border-radius: 7px !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
}
.category-grid {
    grid-template-columns: repeat(2,minmax(0,1fr)) !important;
    gap: 14px !important;
}
.category-card {
    min-height: 0 !important;
    padding: 18px !important;
    border: 1px solid #E3D5CC !important;
    border-left: 3px solid #7892A8 !important;
    border-radius: 10px !important;
    background: #FFFCF8 !important;
    box-shadow: 0 3px 12px rgba(75,42,36,.045) !important;
    transition: border-color .18s ease, box-shadow .18s ease, transform .18s ease !important;
}
/* Remove decorative corner rings and other ornamental card flourishes. */
.category-card::before,
.category-card::after { display: none !important; content: none !important; }
.category-card:nth-child(4n+2) { border-left-color: #D5A39C !important; }
.category-card:nth-child(4n+3) { border-left-color: #49677F !important; }
.category-card:nth-child(4n+4) { border-left-color: #A88A7C !important; }
.category-card:hover {
    transform: translateY(-2px) !important;
    border-color: #C8D9E8 !important;
    box-shadow: 0 8px 18px rgba(75,42,36,.075) !important;
}
.category-card-top {
    gap: 12px !important;
    padding-bottom: 13px !important;
    border-bottom: 1px solid #EEE5DE !important;
}
.category-symbol {
    width: 42px !important;
    height: 42px !important;
    flex-basis: 42px !important;
    border: 1px solid #D6E2EA !important;
    border-radius: 9px !important;
    background: #EEF3F7 !important;
    color: #49677F !important;
    font-size: 17px !important;
    box-shadow: none !important;
}
.category-card:nth-child(4n+2) .category-symbol {
    border-color: #E7C9C5 !important;
    background: #F7ECEA !important;
    color: #98635D !important;
}
.category-card:nth-child(4n+4) .category-symbol {
    border-color: #E3D5CC !important;
    background: #F3ECE6 !important;
    color: #65483F !important;
}
.category-id {
    margin-bottom: 4px !important;
    color: #88756E !important;
    font-size: 8px !important;
    letter-spacing: .85px !important;
}
.category-name {
    color: #4B2A24 !important;
    font-size: 14px !important;
    font-weight: 900 !important;
}
.category-description {
    min-height: 48px !important;
    padding: 12px 0 !important;
    color: #786A63 !important;
    font-size: 10px !important;
    line-height: 1.6 !important;
}
.usage-row { gap: 8px !important; margin-bottom: 11px !important; }
.usage-chip {
    padding: 9px 10px !important;
    border: 1px solid #D6E2EA !important;
    border-radius: 7px !important;
    background: #F0F4F7 !important;
    color: #49677F !important;
}
.usage-chip.provider {
    border-color: #E7C9C5 !important;
    background: #F8EFED !important;
    color: #76524B !important;
}
.usage-chip span { font-size: 7px !important; letter-spacing: .65px !important; }
.usage-chip strong { font-size: 11px !important; }
.card-actions {
    gap: 7px !important;
    padding-top: 10px !important;
    border-top: 1px solid #EEE5DE !important;
}
.btn-edit, .btn-delete, .btn-in-use {
    min-height: 30px !important;
    padding: 6px 10px !important;
    border-radius: 6px !important;
    font-size: 9px !important;
}
.btn-edit { background: #EEF3F7 !important; color: #49677F !important; }
.btn-edit:hover { background: #D6E2EA !important; color: #294F6C !important; }
.btn-delete { background: #F7E8E5 !important; color: #914E48 !important; }
.btn-in-use { background: #F1ECE7 !important; color: #786A63 !important; }
.provider-dashboard-footer {
    margin-top: 16px !important;
    border-top-color: #E3D5CC !important;
    color: #88756E !important;
}
@media (max-width: 900px) {
    .content-layout { grid-template-columns: 1fr !important; }
    .form-panel { position: static !important; }
}
@media (max-width: 650px) {
    .page-shell { width: 92% !important; padding-top: 23px !important; }
    .hero-copy { display: flex !important; align-items: flex-start !important; }
    .hero-note { align-self: flex-start !important; }
    .category-grid { grid-template-columns: 1fr !important; }
}


/* Match the clean, professional page introduction used on Manage Providers. */
.page-intro {
    display: flex !important;
    align-items: flex-end !important;
    justify-content: space-between !important;
    gap: 20px !important;
    margin: 0 0 25px !important;
    padding: 0 0 20px !important;
    border: 0 !important;
    border-bottom: 1px solid #E3D5CC !important;
    border-radius: 0 !important;
    background: transparent !important;
    box-shadow: none !important;
    overflow: visible !important;
}
.page-intro > div:first-child {
    min-width: 0;
}
.page-intro .eyebrow {
    display: flex !important;
    align-items: center !important;
    gap: 8px !important;
    margin: 0 0 8px !important;
    color: #49677F !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    letter-spacing: 1.7px !important;
    text-transform: uppercase !important;
}
.page-intro .eyebrow::before {
    content: "" !important;
    display: block !important;
    width: 24px !important;
    height: 2px !important;
    background: #7892A8 !important;
}
.page-intro h1 {
    display: flex !important;
    align-items: center !important;
    gap: 0 !important;
    margin: 0 !important;
    color: #4B2A24 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: clamp(26px, 3vw, 36px) !important;
    font-weight: 600 !important;
    letter-spacing: -.5px !important;
    line-height: 1.2 !important;
}
.page-intro h1 > i {
    display: inline !important;
    width: auto !important;
    height: auto !important;
    margin: 0 8px 0 0 !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: transparent !important;
    color: #7892A8 !important;
    box-shadow: none !important;
    font-size: .82em !important;
    vertical-align: 2px !important;
}
.page-intro p {
    margin: 8px 0 0 !important;
    color: #88756E !important;
    font-size: 13px !important;
    line-height: 1.5 !important;
}
.intro-mark {
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
    flex: 0 0 auto !important;
    padding: 10px 14px !important;
    border: 1px solid #E3D5CC !important;
    border-radius: 999px !important;
    background: #FFFCF8 !important;
    color: #65483F !important;
    font-size: 11px !important;
    font-weight: 800 !important;
    white-space: nowrap !important;
}
.intro-mark i {
    color: #7892A8 !important;
    font-size: 15px !important;
}
@media (max-width: 850px) {
    .page-intro {
        align-items: flex-start !important;
        flex-direction: column !important;
        gap: 14px !important;
    }
    .intro-mark { font-size: 10px !important; }
}
@media (max-width: 600px) {
    .page-intro h1 { font-size: 28px !important; }
    .page-intro p { font-size: 12px !important; }
}

</style>

<style>

/* Manage Categories hero, styled to match the Manage Providers banner */
.page-shell {
    width: min(1676px, 96%) !important;
    max-width: 1676px !important;
    padding-top: 18px !important;
}
.page-intro.category-hero {
    position: relative !important;
    isolation: isolate !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 28px !important;
    min-height: 181px !important;
    margin: 0 0 21px !important;
    padding: 29px 38px !important;
    overflow: hidden !important;
    border: 0 !important;
    border-radius: 26px !important;
    background: linear-gradient(108deg, #4B2A24 0%, #65483F 57%, #555761 100%) !important;
    box-shadow: 0 14px 34px rgba(75,42,36,.13) !important;
}
.page-intro.category-hero::before {
    content: "" !important;
    position: absolute !important;
    z-index: -1 !important;
    top: -174px !important;
    right: 11% !important;
    width: 370px !important;
    height: 370px !important;
    border: 1px solid rgba(255,249,242,.18) !important;
    border-radius: 50% !important;
    box-shadow: 0 0 0 34px rgba(255,249,242,.035), 0 0 0 70px rgba(255,249,242,.027), 0 0 0 108px rgba(255,249,242,.02) !important;
    pointer-events: none !important;
}
.page-intro.category-hero::after { display: none !important; }
.category-hero-copy {
    position: relative !important;
    z-index: 1 !important;
    min-width: 0 !important;
}
.category-hero .eyebrow {
    margin: 0 0 14px !important;
    color: #E7C9C5 !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    letter-spacing: 1.8px !important;
}
.category-hero .eyebrow::before {
    width: 30px !important;
    background: #E7C9C5 !important;
}
.category-hero h1 {
    margin: 0 !important;
    color: #FFFCF8 !important;
    font-family: 'Playfair Display', Georgia, serif !important;
    font-size: clamp(32px, 3.2vw, 46px) !important;
    font-weight: 600 !important;
    letter-spacing: -.8px !important;
    line-height: 1.12 !important;
}
.category-hero h1 > i {
    margin-right: 10px !important;
    color: #DCE8DF !important;
    font-size: .72em !important;
}
.category-hero p {
    margin: 10px 0 0 !important;
    color: rgba(255,252,248,.78) !important;
    font-size: 13px !important;
    line-height: 1.55 !important;
}
.category-hero .category-hero-mark {
    position: relative !important;
    z-index: 1 !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 11px !important;
    flex: 0 0 auto !important;
    padding: 16px 20px !important;
    border: 1px solid rgba(255,252,248,.28) !important;
    border-radius: 999px !important;
    background: rgba(255,252,248,.10) !important;
    color: #FFFCF8 !important;
    font-size: 11px !important;
    font-weight: 850 !important;
    white-space: nowrap !important;
    backdrop-filter: blur(5px) !important;
}
.category-hero .category-hero-mark i {
    color: #DCE8DF !important;
    font-size: 17px !important;
}
@media (max-width: 700px) {
    .page-shell { width: 94% !important; padding-top: 16px !important; }
    .page-intro.category-hero { align-items: flex-start !important; flex-direction: column !important; min-height: 0 !important; gap: 18px !important; padding: 25px 23px !important; border-radius: 20px !important; }
    .category-hero h1 { font-size: clamp(29px, 8vw, 36px) !important; }
    .category-hero .category-hero-mark { padding: 11px 14px !important; font-size: 10px !important; }
    .page-intro.category-hero::before { right: -100px !important; top: -160px !important; }
}

</style>

<style id="manage-providers-reference-page-gutters">
/* Match the Manage Providers reference: 24px page gutters on desktop. */
html, body { width: 100% !important; }
main.page-shell {
    box-sizing: border-box !important;
    width: 100% !important;
    max-width: none !important;
    margin: 0 !important;
    padding: 22px 24px 34px !important;
}
.page-intro.category-hero {
    width: 100% !important;
    margin: 0 0 17px !important;
}
.content-layout {
    width: 100% !important;
    margin: 0 !important;
}
@media (max-width: 760px) {
    main.page-shell {
        padding: 16px 16px 28px !important;
    }
}
@media (max-width: 420px) {
    main.page-shell {
        padding: 12px 12px 24px !important;
    }
}
</style>

<style id="manage-providers-reference-gutters">
/* Match the centred page width and outer gutters shown on Manage Providers. */
main.page-shell {
    box-sizing: border-box !important;
    width: 90% !important;
    max-width: none !important;
    margin: 0 auto !important;
    padding: 26px 0 34px !important;
}
.page-intro.category-hero {
    width: 100% !important;
    margin: 0 0 21px !important;
}
.content-layout {
    width: 100% !important;
    margin: 0 !important;
}
@media (max-width: 760px) {
    main.page-shell {
        width: 94% !important;
        padding: 20px 0 28px !important;
    }
}
@media (max-width: 420px) {
    main.page-shell {
        width: 96% !important;
        padding: 16px 0 24px !important;
    }
}
</style>

<style id="manage-categories-hero-compact">
/* Make the Manage Categories hero more compact while retaining its design. */
.page-intro.category-hero {
    min-height: 140px !important;
    padding: 22px 32px !important;
    margin-bottom: 18px !important;
    border-radius: 22px !important;
}
.category-hero .eyebrow {
    margin-bottom: 9px !important;
    font-size: 9px !important;
    letter-spacing: 1.5px !important;
}
.category-hero h1 {
    font-size: clamp(27px, 2.7vw, 37px) !important;
    line-height: 1.12 !important;
}
.category-hero p {
    margin-top: 7px !important;
    font-size: 12px !important;
}
.category-hero .category-hero-mark {
    padding: 11px 15px !important;
    font-size: 10px !important;
}
.category-hero .category-hero-mark i {
    font-size: 15px !important;
}
@media (max-width: 700px) {
    .page-intro.category-hero { padding: 20px 19px !important; gap: 13px !important; }
    .category-hero h1 { font-size: clamp(25px, 7vw, 32px) !important; }
}
</style>


<style id="manage-categories-bold-brown-theme">
/* Match the bold brown summary-card treatment used on Manage Bookings. */
.category-card {
    background: linear-gradient(135deg, #4B2A24 0%, #65483F 100%) !important;
    border: 1px solid rgba(75,42,36,.55) !important;
    border-left: 4px solid #D5A39C !important;
    border-radius: 13px !important;
    box-shadow: 0 8px 20px rgba(75,42,36,.13) !important;
}
.category-card:nth-child(4n+1) { border-left-color: #7892A8 !important; }
.category-card:nth-child(4n+2) { border-left-color: #E7C9C5 !important; }
.category-card:nth-child(4n+3) { border-left-color: #A9C7B2 !important; }
.category-card:nth-child(4n+4) { border-left-color: #D8B77A !important; }
.category-card:hover {
    border-color: rgba(231,201,197,.7) !important;
    box-shadow: 0 11px 24px rgba(75,42,36,.2) !important;
}
.category-card-top { border-bottom-color: rgba(255,255,255,.2) !important; }
.category-symbol,
.category-card:nth-child(4n+2) .category-symbol,
.category-card:nth-child(4n+4) .category-symbol {
    border: 1px solid rgba(255,255,255,.25) !important;
    background: rgba(255,255,255,.13) !important;
    color: #FFF8F2 !important;
}
.category-id { color: #E7C9C5 !important; }
.category-name { color: #FFFCF8 !important; }
.category-description { color: rgba(255,248,242,.82) !important; }
.usage-chip, .usage-chip.provider {
    border: 1px solid rgba(255,255,255,.24) !important;
    border-radius: 8px !important;
    background: rgba(255,255,255,.13) !important;
    color: #FFF8F2 !important;
}
.usage-chip i { color: #F4DCD5 !important; }
.usage-chip span { color: rgba(255,248,242,.78) !important; }
.usage-chip strong { color: #FFFFFF !important; }
.card-actions { border-top-color: rgba(255,255,255,.2) !important; }
.btn-edit { background: #EAF1F5 !important; color: #365B73 !important; }
.btn-edit:hover { background: #D6E5EE !important; color: #294F6C !important; }
.btn-in-use { background: rgba(255,255,255,.14) !important; color: #FFF8F2 !important; border: 1px solid rgba(255,255,255,.18) !important; }
.btn-delete { background: #F7E8E5 !important; color: #914E48 !important; }
</style>


<style id="manage-categories-complaints-theme">
/* Full-page colour language matched to Manage Complaints */
:root {
  --cream:#F1E9E1; --paper:#FFFCF8; --brown:#4B2A24; --brown-soft:#65483F;
  --muted:#88756E; --blue:#7892A8; --blue-deep:#49677F; --blue-soft:#C8D9E8;
  --pink:#E7C9C5; --line:#E3D5CC; --sage:#DCE7D8; --gold:#F0E3C9;
}
html, body { background:#F1E9E1 !important; color:#65483F !important; }
body {
  background-image:radial-gradient(circle at 92% 9%,rgba(120,146,168,.16),transparent 25%),
    radial-gradient(circle at 5% 34%,rgba(231,201,197,.22),transparent 23%) !important;
  font-family:'Nunito',sans-serif !important;
}
/* Announcement and navigation */
.announcement-bar { background:linear-gradient(90deg,#4B2A24,#65483F 55%,#49677F) !important; color:#FFF9F2 !important; }
.announcement-bar i { color:#DCEAF5 !important; }
.admin-topbar { background:#FFFCF8 !important; border-bottom:1px solid #E3D5CC !important; box-shadow:none !important; }
.admin-brand,.admin-brand span,.admin-brand i { color:#4B2A24 !important; }
.admin-navlinks a { color:#4B2A24 !important; }
.admin-navlinks a:hover,.admin-navlinks a.active { color:#49677F !important; }
.admin-navlinks a.active:after { background:#7892A8 !important; }
.admin-navright a { background:#E7C9C5 !important; color:#4B2A24 !important; }
.admin-navright a:hover { background:#C8D9E8 !important; }
/* Page frame and hero */
.page-shell { color:#65483F !important; }
.page-shell:before,.page-shell:after { border-color:rgba(120,146,168,.12) !important; }
.page-intro.category-hero {
  background:radial-gradient(circle at 9% 18%,rgba(231,201,197,.52),transparent 25%),
    radial-gradient(circle at 91% 12%,rgba(200,217,232,.62),transparent 29%),
    linear-gradient(112deg,#FFFCF8 0%,#F8F0EA 52%,#EDF3F6 100%) !important;
  border:1px solid #DCCBC1 !important;
  box-shadow:0 12px 30px rgba(75,42,36,.075),inset 0 3px 0 #E7C9C5 !important;
}
.page-intro.category-hero:before {
  border-color:rgba(73,103,127,.25) !important;
  box-shadow:0 0 0 20px rgba(120,146,168,.07),0 0 0 40px rgba(120,146,168,.045),0 0 0 68px rgba(120,146,168,.025) !important;
}
.category-hero .eyebrow { color:#49677F !important; }
.category-hero .eyebrow:before { background:#C58F87 !important; }
.category-hero h1 { color:#4B2A24 !important; }
.category-hero h1 i { color:#7892A8 !important; }
.category-hero p { color:#88756E !important; }
.category-hero .intro-mark,.category-hero-mark {
  background:rgba(255,252,248,.82) !important; border:1px solid #E4C9C2 !important;
  color:#65483F !important; box-shadow:0 4px 12px rgba(75,42,36,.045) !important;
}
.category-hero .intro-mark i,.category-hero-mark i { color:#B77C74 !important; }
/* Feedback messages */
.alert { border:0 !important; border-radius:12px !important; box-shadow:0 5px 14px rgba(75,42,36,.045) !important; }
.alert-success { background:#DCE7D8 !important; color:#435C45 !important; }
.alert-danger { background:#EBCDC8 !important; color:#793F39 !important; }
.alert-warning { background:#F0E3C9 !important; color:#795B2D !important; }
/* Editor panel */
.form-panel {
  background:linear-gradient(135deg,#FFFCF8 0%,#F9F6F2 100%) !important;
  border:1px solid #E1D2C8 !important; border-top:3px solid #7892A8 !important;
  border-radius:16px !important; box-shadow:0 8px 22px rgba(75,42,36,.065) !important;
}
.form-panel:before { background:linear-gradient(90deg,#7892A8,#C58F87,#879B80) !important; }
.section-kicker { color:#49677F !important; }
.form-panel h2,.list-heading h2 { color:#4B2A24 !important; }
.form-panel>p,.list-heading p { color:#907C73 !important; }
.form-label { color:#65483F !important; }
.form-control,.form-select {
  border-color:#D8C9BF !important; background:#FBF7F2 !important; color:#4B2A24 !important;
}
.form-control:focus,.form-select:focus { border-color:#7892A8 !important; background:#fff !important; box-shadow:0 0 0 3px rgba(73,103,127,.13) !important; }
.form-control::placeholder { color:#A79B96 !important; }
.btn-primary-custom { background:linear-gradient(110deg,#4B2A24,#65483F) !important; color:#fff !important; box-shadow:0 4px 10px rgba(75,42,36,.15) !important; }
.btn-primary-custom:hover { background:#49677F !important; }
.btn-cancel { background:#F5EAE5 !important; border:1px solid #E7D3CB !important; color:#65483F !important; }
.btn-cancel:hover { background:#E7C9C5 !important; }
.form-hint,.editor-note,.form-panel small { color:#88756E !important; }
/* Directory heading and count */
.list-heading { border-bottom-color:#E3D5CC !important; }
.list-heading h2 { color:#4B2A24 !important; }
.list-heading p { color:#907C73 !important; }
.count-pill { background:#EAF1F6 !important; border:1px solid #CADBE6 !important; color:#49677F !important; }
/* Category tiles: soft paper cards with the complaint-page accent palette */
.category-card {
  background:linear-gradient(135deg,#FFFCF8 0%,#F9F6F2 100%) !important;
  border:1px solid #E1D2C8 !important; border-left:4px solid #7892A8 !important;
  border-radius:15px !important; box-shadow:0 7px 18px rgba(75,42,36,.065) !important;
}
.category-card:nth-child(4n+1) { border-left-color:#7892A8 !important; }
.category-card:nth-child(4n+2) { border-left-color:#C58F87 !important; }
.category-card:nth-child(4n+3) { border-left-color:#879B80 !important; }
.category-card:nth-child(4n+4) { border-left-color:#D3B27A !important; }
.category-card:after { border-color:rgba(120,146,168,.14) !important; }
.category-card:hover { background:#FFFCF8 !important; border-color:#DCCBC1 !important; box-shadow:0 12px 22px rgba(75,42,36,.11) !important; }
.category-card-top { border-bottom-color:#EEE4DC !important; }
.category-symbol { background:#EAF1F6 !important; border:1px solid #CADBE6 !important; color:#49677F !important; box-shadow:0 4px 9px rgba(73,103,127,.08) !important; }
.category-card:nth-child(4n+2) .category-symbol { background:#F5E8E4 !important; border-color:#E5CEC5 !important; color:#A95F55 !important; }
.category-card:nth-child(4n+3) .category-symbol { background:#E5EDE1 !important; border-color:#D0DDCA !important; color:#526B50 !important; }
.category-card:nth-child(4n+4) .category-symbol { background:#F5EEDC !important; border-color:#E8D9B8 !important; color:#8B6B37 !important; }
.category-id { color:#88756E !important; }
.category-name { color:#4B2A24 !important; }
.category-description { color:#88756E !important; }
.usage-row { gap:8px !important; }
.usage-chip { background:#EAF1F6 !important; border:1px solid #CADBE6 !important; color:#49677F !important; }
.usage-chip.provider { background:#F7EDEA !important; border:1px solid #E8C9C2 !important; color:#80564E !important; }
.usage-chip i { color:#49677F !important; }
.usage-chip.provider i { color:#A95F55 !important; }
.usage-chip span { color:#806D65 !important; }
.usage-chip strong { color:#4B2A24 !important; }
.card-actions { border-top-color:#EEE4DC !important; }
.btn-edit { background:#EAF1F6 !important; color:#49677F !important; }
.btn-edit:hover { background:#D6E5EE !important; color:#294F6C !important; }
.btn-in-use { background:#F3EAE3 !important; color:#65483F !important; border:1px solid #E4D5CB !important; }
.btn-delete { background:#F7E8E5 !important; color:#914E48 !important; }
/* Footer and responsive polish */
.provider-dashboard-footer { border-top-color:#DCCDC3 !important; color:#8B776E !important; background:transparent !important; }
@media(max-width:850px){ .form-panel { background:linear-gradient(135deg,#FFFCF8 0%,#F9F6F2 100%) !important; } }
@media(max-width:600px){ .page-intro.category-hero { background:linear-gradient(135deg,#FFFCF8,#F2F5F7) !important; } }
</style>



<style id="manage-categories-redesign-and-notifications">
/* Refreshed service-category workspace */
body { background: #F5F2EE !important; }
body::before {
 content:""; position:fixed; inset:0; pointer-events:none; z-index:-1;
 background: radial-gradient(circle at 8% 23%, rgba(200,217,232,.48), transparent 24%), radial-gradient(circle at 92% 72%, rgba(231,201,197,.34), transparent 25%);
}
.page-shell { width:min(1500px,94%) !important; max-width:1500px !important; padding:26px 0 42px !important; }
.page-intro.category-hero { min-height:190px !important; margin-bottom:25px !important; padding:32px 40px !important; border-radius:25px !important; background:linear-gradient(112deg,#432720 0%,#65483F 53%,#536A7D 100%) !important; box-shadow:0 16px 38px rgba(67,39,32,.17) !important; }
.page-intro.category-hero::before { width:360px !important; height:360px !important; right:8% !important; top:-205px !important; border:1px solid rgba(255,255,255,.14) !important; border-radius:50% !important; }
.page-intro.category-hero::after { content:""; position:absolute; width:210px; height:210px; right:4%; bottom:-145px; border:1px solid rgba(255,255,255,.16); border-radius:50%; }
.category-hero-copy,.category-hero-mark { position:relative; z-index:1; }
.category-hero .eyebrow { color:#D9E5ED !important; letter-spacing:2px !important; font-size:10px !important; }
.category-hero h1 { color:#FFF9F3 !important; font-size:clamp(29px,3vw,39px) !important; letter-spacing:-.5px !important; }
.category-hero p { color:#E9DED6 !important; font-size:13px !important; max-width:560px; }
.category-hero-mark { background:rgba(255,252,248,.12) !important; border:1px solid rgba(255,255,255,.25) !important; color:#FFF9F3 !important; backdrop-filter:blur(8px); }
.category-hero-mark i { color:#D7E5EF !important; }
.content-layout { grid-template-columns:minmax(285px,340px) minmax(0,1fr) !important; gap:24px !important; align-items:start !important; }
.form-panel { position:sticky !important; top:24px !important; padding:25px 23px 22px !important; border:1px solid #E5D9D0 !important; border-radius:21px !important; background:linear-gradient(155deg,#FFFEFC 0%,#F8F3EE 100%) !important; box-shadow:0 12px 30px rgba(75,42,36,.09) !important; }
.form-panel:before { height:5px !important; margin:-25px -23px 21px !important; border-radius:21px 21px 0 0 !important; background:linear-gradient(90deg,#6F91AC,#A9BECE,#D9A9A4) !important; }
.form-panel h2,.list-heading h2 { color:#4B2A24 !important; font-size:24px !important; }
.form-panel>p,.list-heading p { color:#82736D !important; font-size:12px !important; line-height:1.65 !important; }
.form-panel .form-label { color:#59443D !important; font-size:11px !important; font-weight:800 !important; }
.form-panel .form-control { min-height:44px; border:1px solid #E2D7CF !important; border-radius:11px !important; background:#FFFEFC !important; color:#4B2A24 !important; box-shadow:none !important; font-size:12px !important; }
.form-panel textarea.form-control { min-height:125px; resize:vertical; }
.form-panel .form-control:focus { border-color:#8CA7BC !important; box-shadow:0 0 0 3px rgba(120,146,168,.14) !important; }
.btn-primary-custom { border-radius:11px !important; padding:11px 16px !important; background:linear-gradient(135deg,#65483F,#4B2A24) !important; box-shadow:0 6px 13px rgba(75,42,36,.15) !important; }
.btn-cancel { border-radius:11px !important; }
.form-tip { border-radius:12px !important; background:#EAF0F4 !important; border:1px solid #D8E2EA !important; color:#526C80 !important; }
.list-area { padding:3px 0 0 !important; }
.list-heading { align-items:center !important; margin:0 0 16px !important; padding:0 2px !important; }
.count-pill { padding:8px 13px !important; border:1px solid #D7E1E9 !important; border-radius:30px !important; background:#EAF0F4 !important; color:#526C80 !important; font-size:10px !important; font-weight:900 !important; }
.category-grid { gap:16px !important; }
.category-card { position:relative !important; min-height:220px; padding:20px !important; border:1px solid #E8DED6 !important; border-radius:19px !important; background:linear-gradient(145deg,#FFFEFC 0%,#FAF7F3 100%) !important; box-shadow:0 8px 22px rgba(75,42,36,.055) !important; overflow:hidden !important; }
.category-card:before { content:"" !important; position:absolute !important; top:0 !important; left:0 !important; right:0 !important; height:4px !important; background:linear-gradient(90deg,#7892A8,#B7C9D6,#D9B0AA) !important; opacity:1 !important; }
.category-card:after { width:110px !important; height:110px !important; right:-55px !important; bottom:-62px !important; border:1px solid rgba(120,146,168,.15) !important; border-radius:50% !important; }
.category-card:hover { transform:translateY(-4px) !important; border-color:#D3DEE6 !important; box-shadow:0 15px 28px rgba(75,42,36,.10) !important; }
.category-card-top { gap:13px !important; padding-bottom:15px !important; border-color:#EDE5DF !important; }
.category-symbol { width:48px !important; height:48px !important; flex-basis:48px !important; border-radius:15px !important; background:linear-gradient(145deg,#EAF0F4,#D8E3EB) !important; color:#58758D !important; font-size:20px !important; }
.category-id { color:#8296A6 !important; font-size:9px !important; letter-spacing:1.2px !important; }
.category-name { color:#4B2A24 !important; font-size:18px !important; }
.category-description { min-height:42px; color:#786B64 !important; font-size:11px !important; line-height:1.65 !important; }
.usage-row { gap:9px !important; margin-top:15px !important; }
.usage-chip { padding:10px 11px !important; border-radius:12px !important; background:#EDF2F6 !important; border-color:#E0E8EE !important; }
.usage-chip.provider { background:#F5EFEB !important; border-color:#EBE0D9 !important; }
.card-actions { margin-top:15px !important; padding-top:13px !important; border-top:1px solid #EEE5DE !important; }
.btn-edit,.btn-delete,.btn-in-use { border-radius:9px !important; }
.empty-state { border:1px dashed #D8C9BE !important; border-radius:18px !important; background:#FFFCF8 !important; }
@media(max-width:950px) { .content-layout { grid-template-columns:1fr !important; } .form-panel { position:relative !important; top:auto !important; } }
@media(max-width:620px) { .page-intro.category-hero { padding:25px 23px !important; } .category-grid { grid-template-columns:1fr !important; } .list-heading { align-items:flex-start !important; flex-direction:column !important; } }

/* ADMIN NOTIFICATION DROPDOWN: isolate all dropdown links from nav icon rules. */
.admin-navright .admin-notification-wrap {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    flex: 0 0 31px !important;
    width: 31px !important;
    height: 31px !important;
}
.admin-navright .admin-notification-toggle {
    position: relative !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 31px !important;
    height: 31px !important;
    min-width: 31px !important;
    padding: 0 !important;
    border: 0 !important;
    border-radius: 50% !important;
    background: #E7C9C5 !important;
    color: #4B2A24 !important;
    cursor: pointer !important;
}
.admin-navright .admin-notification-toggle:hover,
.admin-navright .admin-notification-toggle[aria-expanded="true"] {
    background: #C8D9E8 !important;
}
.admin-navright .admin-notification-toggle > i { font-size: 15px !important; }
.admin-notification-badge {
    position: absolute !important;
    top: -5px !important;
    right: -7px !important;
    display: grid !important;
    place-items: center !important;
    min-width: 16px !important;
    height: 16px !important;
    padding: 0 4px !important;
    border: 2px solid #FFFCF8 !important;
    border-radius: 20px !important;
    background: #A96F68 !important;
    color: #fff !important;
    font: 800 8px 'Nunito', sans-serif !important;
}
.admin-navright .dropdown-menu.admin-notification-menu {
    position: absolute !important;
    inset: 100% 0 auto auto !important;
    transform: translate3d(0, 12px, 0) !important;
    width: 360px !important;
    max-width: calc(100vw - 24px) !important;
    min-width: 0 !important;
    margin: 0 !important;
    padding: 0 !important;
    border: 1px solid #D9E0E8 !important;
    border-radius: 13px !important;
    overflow: hidden !important;
    background: #FFFCF8 !important;
    box-shadow: 0 12px 30px rgba(75,42,36,.16) !important;
    z-index: 2000 !important;
}
.admin-notification-heading {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 12px !important;
    padding: 14px 16px !important;
    background: #E7EDF2 !important;
    border-bottom: 1px solid #C8D9E8 !important;
}
.admin-notification-heading strong { display:block; color:#4B2A24; font:700 14px 'Playfair Display',serif; }
.admin-notification-heading small { display:block; margin-top:2px; color:#88756E; font:600 10px 'Nunito',sans-serif; }
.admin-notification-heading > span { padding:5px 9px; border-radius:20px; background:#C8D9E8; color:#49677F; font:800 9px 'Nunito',sans-serif; white-space:nowrap; }
.admin-notification-list { max-height:330px !important; overflow-y:auto !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item {
    position: relative !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: flex-start !important;
    gap: 11px !important;
    width: 100% !important;
    min-width: 0 !important;
    height: auto !important;
    min-height: 0 !important;
    padding: 13px 14px !important;
    border: 0 !important;
    border-bottom: 1px solid #E9DED6 !important;
    border-radius: 0 !important;
    background: #FFFCF8 !important;
    color: #65483F !important;
    text-align: left !important;
    white-space: normal !important;
    text-decoration: none !important;
}
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item:hover,
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-item.unread {
    background: #EEF3F7 !important;
    color: #4B2A24 !important;
}
.admin-notification-icon { flex:0 0 34px; width:34px; height:34px; display:grid; place-items:center; border-radius:10px; background:#DCE7EF; color:#49677F; }
.admin-notification-copy { min-width:0; flex:1; display:block; }
.admin-notification-copy strong { display:block; margin-bottom:3px; color:#4B2A24; font:800 11px 'Nunito',sans-serif; }
.admin-notification-copy > span { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; color:#786B64; font:500 10px/1.5 'Nunito',sans-serif; }
.admin-notification-copy small { display:block; margin-top:5px; color:#8995A6; font:600 9px 'Nunito',sans-serif; }
.admin-notification-dot { flex:0 0 7px; width:7px; height:7px; margin-top:5px; border-radius:50%; background:#6F91AC; }
.admin-notification-empty { display:flex; flex-direction:column; align-items:center; gap:8px; padding:27px 15px; color:#88756E; font:600 11px 'Nunito',sans-serif; text-align:center; }
.admin-notification-empty i { color:#7892A8; font-size:23px; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer {
    position: relative !important;
    display: block !important;
    width: 100% !important;
    min-width: 0 !important;
    height: auto !important;
    min-height: 0 !important;
    margin: 0 !important;
    padding: 12px 15px !important;
    border: 0 !important;
    border-radius: 0 !important;
    background: #E7EDF2 !important;
    color: #4B2A24 !important;
    font: 900 10px/1.5 'Nunito',sans-serif !important;
    text-align: center !important;
    white-space: normal !important;
    text-decoration: none !important;
}
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer:hover { background:#DCE7EF !important; color:#49677F !important; }
.admin-navright .dropdown-menu.admin-notification-menu a.admin-notification-footer i { display:inline !important; font-size:11px !important; }
@media(max-width:600px) {
    .admin-navright .dropdown-menu.admin-notification-menu { width:min(360px,calc(100vw - 24px)) !important; right:-40px !important; }
}


/* Match the compact height used by the other EaseHome hero banners */
.hero-panel {
    min-height: 0 !important;
    margin-bottom: 24px !important;
}
.hero-copy {
    min-height: 0 !important;
    padding: 18px 36px 19px !important;
}
.hero-copy .eyebrow { margin-bottom: 6px !important; }
.hero-copy h1 { font-size: clamp(26px, 2.8vw, 36px) !important; line-height: 1.08 !important; }
.hero-copy p { margin: 6px 0 0 !important; line-height: 1.45 !important; }
.hero-note { bottom: 18px !important; right: 30px !important; }
@media (max-width: 650px) {
    .hero-copy { padding: 18px 20px !important; }
    .hero-note { position: static !important; margin-top: 9px !important; }
}
</style>

<style id="manage-categories-hero-height-match-providers">
/* Match the actual Manage Providers hero banner dimensions. */
.page-intro.category-hero {
    box-sizing: border-box !important;
    min-height: 145px !important;
    height: 145px !important;
    padding: 23px 30px !important;
    margin-bottom: 17px !important;
    border-radius: 21px !important;
}
.category-hero .eyebrow { margin-bottom: 9px !important; }
.category-hero h1 { font-size: clamp(27px, 2.9vw, 37px) !important; line-height: 1.12 !important; }
.category-hero p { margin-top: 7px !important; font-size: 12px !important; line-height: 1.55 !important; }
.category-hero .category-hero-mark { padding: 9px 13px !important; font-size: 10px !important; }
.category-hero .category-hero-mark i { font-size: 15px !important; }
@media (max-width: 700px) {
    .page-intro.category-hero { height: auto !important; min-height: 0 !important; padding: 23px 20px !important; }
}
</style>


<style id="manage-categories-rich-page-background">
/* Add depth to the page canvas without changing the category cards or layout. */
html { background: #F3EEE9 !important; }
body {
    position: relative !important;
    isolation: isolate !important;
    background-color: #F3EEE9 !important;
    background-image:
        radial-gradient(ellipse 620px 420px at 3% 12%, rgba(201, 151, 160, .24), transparent 72%),
        radial-gradient(ellipse 700px 480px at 97% 16%, rgba(133, 166, 187, .25), transparent 70%),
        radial-gradient(ellipse 680px 460px at 15% 88%, rgba(172, 190, 155, .20), transparent 72%),
        radial-gradient(ellipse 760px 520px at 92% 86%, rgba(224, 190, 151, .20), transparent 72%),
        linear-gradient(135deg, #F7F2ED 0%, #F0EBE6 48%, #F6F1EC 100%) !important;
    background-attachment: fixed !important;
}
body::before, body::after {
    content: "" !important;
    position: fixed !important;
    z-index: -1 !important;
    display: block !important;
    pointer-events: none !important;
    border-radius: 50% !important;
}
body::before {
    width: 460px !important; height: 460px !important;
    top: 105px !important; left: -245px !important;
    border: 1px solid rgba(174, 126, 135, .19) !important;
    box-shadow: 0 0 0 22px rgba(174,126,135,.035), 0 0 0 52px rgba(174,126,135,.025), 0 0 0 88px rgba(174,126,135,.018) !important;
}
body::after {
    width: 540px !important; height: 540px !important;
    right: -300px !important; bottom: -210px !important;
    border: 1px solid rgba(105, 139, 160, .20) !important;
    box-shadow: 0 0 0 24px rgba(105,139,160,.04), 0 0 0 58px rgba(105,139,160,.027), 0 0 0 96px rgba(105,139,160,.018) !important;
}
.main { position: relative !important; z-index: 0 !important; }
@media (max-width: 650px) {
    body::before { width: 300px !important; height: 300px !important; left: -220px !important; }
    body::after { width: 340px !important; height: 340px !important; right: -250px !important; }
}
</style>



<style id="category-cards-bold-colour-treatment">
/* Stronger category colours: rich, coordinated colour blocks without sacrificing readability. */
.category-card {
  border: 1px solid #C9D8E2 !important;
  border-left: 6px solid #3F7392 !important;
  background: linear-gradient(135deg,#E2EEF6 0%,#F3F7FA 58%,#FFFFFF 100%) !important;
  box-shadow: 0 10px 24px rgba(48,82,108,.13), inset 0 1px 0 rgba(255,255,255,.9) !important;
}
.category-card:nth-child(4n+2) {
  border-color: #E5C3B8 !important;
  border-left-color: #C45F4D !important;
  background: linear-gradient(135deg,#F8E2DC 0%,#FCF0EB 58%,#FFFFFF 100%) !important;
}
.category-card:nth-child(4n+3) {
  border-color: #C7D5BD !important;
  border-left-color: #668451 !important;
  background: linear-gradient(135deg,#E3ECD9 0%,#F1F5EC 58%,#FFFFFF 100%) !important;
}
.category-card:nth-child(4n+4) {
  border-color: #E4D1A7 !important;
  border-left-color: #B18432 !important;
  background: linear-gradient(135deg,#F5E8C9 0%,#FBF5E7 58%,#FFFFFF 100%) !important;
}
.category-card::before {
  height: 6px !important;
  background: linear-gradient(90deg,#285D7C 0%,#5C91AE 55%,rgba(92,145,174,.12) 100%) !important;
}
.category-card:nth-child(4n+2)::before { background:linear-gradient(90deg,#A94336 0%,#D77E69 55%,rgba(215,126,105,.12) 100%) !important; }
.category-card:nth-child(4n+3)::before { background:linear-gradient(90deg,#4F713D 0%,#8FA978 55%,rgba(143,169,120,.12) 100%) !important; }
.category-card:nth-child(4n+4)::before { background:linear-gradient(90deg,#946B20 0%,#C8A456 55%,rgba(200,164,86,.12) 100%) !important; }
.category-card:hover {
  transform: translateY(-5px) !important;
  box-shadow: 0 16px 30px rgba(48,82,108,.18) !important;
}
.category-card-top { border-bottom-color:rgba(77,91,101,.18) !important; }
.category-symbol {
  background:linear-gradient(145deg,#3E7697,#285D7C) !important;
  border:1px solid #285D7C !important;
  color:#FFFFFF !important;
  box-shadow:0 7px 15px rgba(40,93,124,.22) !important;
}
.category-card:nth-child(4n+2) .category-symbol { background:linear-gradient(145deg,#D47A65,#A94336) !important; border-color:#A94336 !important; color:#fff !important; box-shadow:0 7px 15px rgba(169,67,54,.20) !important; }
.category-card:nth-child(4n+3) .category-symbol { background:linear-gradient(145deg,#8DA777,#4F713D) !important; border-color:#4F713D !important; color:#fff !important; box-shadow:0 7px 15px rgba(79,113,61,.20) !important; }
.category-card:nth-child(4n+4) .category-symbol { background:linear-gradient(145deg,#C8A456,#946B20) !important; border-color:#946B20 !important; color:#fff !important; box-shadow:0 7px 15px rgba(148,107,32,.20) !important; }
.category-id { color:#315F7C !important; font-weight:900 !important; }
.category-card:nth-child(4n+2) .category-id { color:#A94336 !important; }
.category-card:nth-child(4n+3) .category-id { color:#4F713D !important; }
.category-card:nth-child(4n+4) .category-id { color:#946B20 !important; }
.category-name { color:#38221E !important; }
.category-description {
  border-left:4px solid #3E7697 !important;
  background:rgba(202,222,235,.72) !important;
  color:#40596A !important;
  font-weight:700 !important;
}
.category-card:nth-child(4n+2) .category-description { border-left-color:#C45F4D !important; background:rgba(244,211,201,.78) !important; color:#75463E !important; }
.category-card:nth-child(4n+3) .category-description { border-left-color:#668451 !important; background:rgba(215,229,204,.82) !important; color:#4E6345 !important; }
.category-card:nth-child(4n+4) .category-description { border-left-color:#B18432 !important; background:rgba(241,226,188,.82) !important; color:#725A2D !important; }
.usage-chip {
  border-color:#B9D0DE !important;
  background:linear-gradient(135deg,#D8E8F1,#EEF5F8) !important;
}
.usage-chip.provider {
  border-color:#E4C4B9 !important;
  background:linear-gradient(135deg,#F4DDD6,#FBF0EC) !important;
}
.usage-chip i { color:#315F7C !important; }
.usage-chip.provider i { color:#B65343 !important; }
.usage-chip span { color:#5A6870 !important; }
.usage-chip strong { color:#38221E !important; }
.card-actions { border-top-color:rgba(76,88,96,.24) !important; }
.btn-edit { background:#285D7C !important; color:#FFFFFF !important; border:1px solid #285D7C !important; }
.btn-edit:hover { background:#1E4963 !important; color:#FFFFFF !important; }
.btn-in-use { background:#F2E3DA !important; color:#784B3F !important; border:1px solid #DDBEB0 !important; }
</style>

</head>

<body>

<div class="announcement-bar" role="note" aria-label="EaseHome service information">
    <div class="announcement-track">
        <div class="announcement-group">
            <span><i class="bi bi-house-heart-fill" aria-hidden="true"></i> Your trusted home maintenance partner</span>
            <span>Manage your EaseHome service directory with care <i class="bi bi-stars" aria-hidden="true"></i></span>
            <span><i class="bi bi-shield-check" aria-hidden="true"></i> Reliable Providers&nbsp; | &nbsp;Safe &amp; Secure</span>
        </div>
        <div class="announcement-group" aria-hidden="true">
            <span><i class="bi bi-house-heart-fill"></i> Your trusted home maintenance partner</span>
            <span>Manage your EaseHome service directory with care <i class="bi bi-stars"></i></span>
            <span><i class="bi bi-shield-check"></i> Reliable Providers&nbsp; | &nbsp;Safe &amp; Secure</span>
        </div>
    </div>
</div>

<header class="admin-topbar">

 <a class="admin-brand" href="dashboard.php"><i class="bi bi-house-heart-fill"></i><span>EaseHome</span></a>

 <nav class="admin-navlinks" aria-label="Administrator navigation">

  <a href="dashboard.php">Dashboard</a>

  <a href="manage_users.php">Users</a>

  <a href="manage_providers.php">Providers</a>

  <a class="active" href="manage_categories.php">Categories</a>

  <a href="manage_bookings.php">Bookings</a>

  <a href="manage_complaints.php">Complaints</a>

 </nav>

 <div class="admin-navright">

  <div class="admin-notification-wrap dropdown">
   <button class="admin-notification-toggle" type="button" id="adminNotificationDropdown" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Open notifications" title="Notifications">
    <i class="bi bi-bell" aria-hidden="true"></i>
    <?php if ($unread_notifications > 0): ?><span class="admin-notification-badge"><?php echo $unread_notifications > 99 ? "99+" : (int)$unread_notifications; ?></span><?php endif; ?>
   </button>
   <div class="dropdown-menu dropdown-menu-end admin-notification-menu" aria-labelledby="adminNotificationDropdown">
    <div class="admin-notification-heading"><div><strong>Notifications</strong><small>Here's what's happening</small></div><span><?php echo (int)$unread_notifications; ?> new</span></div>
    <div class="admin-notification-list">
     <?php if ($recent_notifications && $recent_notifications->num_rows > 0): ?>
      <?php while ($notification = $recent_notifications->fetch_assoc()): ?>
       <a class="admin-notification-item <?php echo !(int)$notification['is_read'] ? 'unread' : ''; ?>" href="../notifications.php">
        <span class="admin-notification-icon"><i class="bi bi-bell" aria-hidden="true"></i></span>
        <span class="admin-notification-copy"><strong><?php echo e($notification['title'] ?? 'Notification'); ?></strong><span><?php echo e($notification['message'] ?? ''); ?></span><small><?php echo !empty($notification['created_at']) ? e(date('d M Y, g:i A', strtotime($notification['created_at']))) : ''; ?></small></span>
        <?php if (!(int)$notification['is_read']): ?><i class="admin-notification-dot" aria-label="Unread"></i><?php endif; ?>
       </a>
      <?php endwhile; ?>
     <?php else: ?><div class="admin-notification-empty"><i class="bi bi-bell-slash" aria-hidden="true"></i><span>You're all caught up. No notifications yet.</span></div><?php endif; ?>
    </div>
    <a class="admin-notification-footer" href="../notifications.php">View all notifications <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
   </div>
  </div>

  <a href="../logout.php" title="Log out" aria-label="Log out"><i class="bi bi-box-arrow-right"></i></a>

 </div>

</header>



<main class="page-shell">

 <section class="page-intro category-hero">
  <div class="category-hero-copy">
   <div class="eyebrow">ADMINISTRATION / SERVICE CATEGORIES</div>
   <h1>
    <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>
    Manage Categories
   </h1>
   <p>Organise the home maintenance services available to customers on EaseHome.</p>
  </div>

  <div class="intro-mark category-hero-mark">
   <i class="bi bi-shield-check" aria-hidden="true"></i>
   Category management workspace
  </div>
 </section>



 <?php if ($message !== ""): ?>

  <div class="alert alert-<?php echo e($message_type); ?> alert-dismissible fade show" role="alert">

   <?php echo e($message); ?>

   <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>

  </div>

 <?php endif; ?>



 <section class="content-layout">

  <aside class="form-panel" id="category-editor">

   <div class="section-kicker">Category editor</div>

   <h2><?php echo $edit_category ? "Edit category" : "Add a category"; ?></h2>

   <p><?php echo $edit_category ? "Make changes to the selected service category." : "Create a service category customers can choose when requesting home maintenance."; ?></p>



   <form method="POST" action="manage_categories.php<?php echo $edit_category ? '?edit=' . (int)$edit_category['category_id'] : ''; ?>">

    <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION["csrf_token"]); ?>">

    <input type="hidden" name="action" value="<?php echo $edit_category ? "edit" : "add"; ?>">

    <?php if ($edit_category): ?>

     <input type="hidden" name="category_id" value="<?php echo (int)$edit_category["category_id"]; ?>">

    <?php endif; ?>



    <div class="mb-3">

     <label class="form-label" for="category_name">Category name</label>

     <input type="text" id="category_name" name="category_name" class="form-control" maxlength="100" placeholder="Example: Plumbing" value="<?php echo e($edit_category["category_name"] ?? ""); ?>" required>

    </div>

    <div class="mb-3">

     <label class="form-label" for="description">Description</label>

     <textarea id="description" name="description" class="form-control" rows="5" placeholder="Describe the service category..." required><?php echo e($edit_category["description"] ?? ""); ?></textarea>

    </div>

    <div class="d-flex gap-2 flex-wrap">

     <button type="submit" class="btn-primary-custom"><i class="bi bi-<?php echo $edit_category ? 'save' : 'plus-lg'; ?>"></i><?php echo $edit_category ? "Update category" : "Add category"; ?></button>

     <?php if ($edit_category): ?><a href="manage_categories.php" class="btn-cancel"><i class="bi bi-x-lg"></i> Cancel</a><?php endif; ?>

    </div>

   </form>



   <div class="form-tip"><i class="bi bi-info-circle"></i><span>Categories linked to service requests or provider services cannot be deleted. This protects existing records.</span></div>

  </aside>



  <section class="list-area">

   <div class="list-heading">

    <div><h2>Category directory</h2><p>Service descriptions and linked activity for each category</p></div>

    <span class="count-pill"><?php echo number_format($total_categories); ?> categories</span>

   </div>



   <div class="category-grid">

   <?php if ($total_categories > 0): ?>

    <?php while ($category = $categories->fetch_assoc()): ?>

     <article class="category-card">

      <div class="category-card-top">

       <span class="category-symbol"><i class="bi bi-tools"></i></span>

       <div class="category-identity">

        <span class="category-id">CATEGORY #<?php echo (int)$category["category_id"]; ?></span>

        <h3 class="category-name"><?php echo e($category["category_name"]); ?></h3>

       </div>

      </div>

      <div class="category-description"><?php echo e($category["description"]); ?></div>

      <div class="usage-row">

       <div class="usage-chip"><i class="bi bi-clipboard-check"></i><div><span>Requests</span><strong><?php echo (int)$category["request_count"]; ?></strong></div></div>

       <div class="usage-chip provider"><i class="bi bi-person-workspace"></i><div><span>Providers</span><strong><?php echo (int)$category["provider_count"]; ?></strong></div></div>

      </div>

      <div class="card-actions">

       <a href="manage_categories.php?edit=<?php echo (int)$category["category_id"]; ?>" class="btn-edit"><i class="bi bi-pencil-square"></i> Edit</a>

       <?php if ((int)$category["request_count"] === 0 && (int)$category["provider_count"] === 0): ?>

        <form method="POST" onsubmit="return confirm('Delete this category?');">

         <input type="hidden" name="csrf_token" value="<?php echo e($_SESSION["csrf_token"]); ?>">

         <input type="hidden" name="action" value="delete">

         <input type="hidden" name="category_id" value="<?php echo (int)$category["category_id"]; ?>">

         <button type="submit" class="btn-delete"><i class="bi bi-trash"></i> Delete</button>

        </form>

       <?php else: ?>

        <button type="button" class="btn-in-use" disabled title="Category is currently in use"><i class="bi bi-lock"></i> In use</button>

       <?php endif; ?>

      </div>

     </article>

    <?php endwhile; ?>

   <?php else: ?>

    <div class="empty-state"><i class="bi bi-grid"></i><strong>No service categories yet</strong><p>Add your first category using the editor on the left.</p></div>

   <?php endif; ?>

   </div>

  </section>

 </section>

 </main>

<footer class="provider-dashboard-footer">EaseHome Administrator Panel · Home maintenance, made easier.</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>


<style>
/* Category directory visual upgrade: richer catalogue cards while preserving the existing layout. */
.list-heading {
  position: relative !important;
  padding: 8px 2px 16px 15px !important;
  border-bottom: 1px solid #D9C9BE !important;
  border-left: 4px solid #7896A8 !important;
  background: linear-gradient(90deg, rgba(226,236,242,.72), rgba(250,246,240,.22) 68%, transparent) !important;
  border-radius: 0 12px 0 0 !important;
}
.list-heading h2 { font-size: 25px !important; letter-spacing: -.45px !important; }
.list-heading p { color: #89766D !important; font-size: 11px !important; }
.count-pill {
  padding: 8px 13px !important;
  border-radius: 999px !important;
  background: linear-gradient(135deg,#E6EFF4,#F7EAE3) !important;
  border: 1px solid #D4DFE4 !important;
  color: #4D6F83 !important;
  box-shadow: 0 3px 9px rgba(69,91,105,.08) !important;
}
.category-grid { gap: 16px !important; }
.category-card {
  position: relative !important;
  padding: 19px !important;
  border: 1px solid #E5D8CF !important;
  border-left: 4px solid #7896A8 !important;
  border-radius: 17px !important;
  background: linear-gradient(145deg,#FFFEFC 0%,#FFFCF8 68%,#F2F6F7 100%) !important;
  box-shadow: 0 7px 18px rgba(75,42,36,.065), inset 0 1px 0 rgba(255,255,255,.9) !important;
  transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease !important;
}
.category-card:nth-child(4n+2) { border-left-color: #C47E6C !important; background: linear-gradient(145deg,#FFFEFC 0%,#FFFCF8 68%,#FAF0EC 100%) !important; }
.category-card:nth-child(4n+3) { border-left-color: #8B9D7B !important; background: linear-gradient(145deg,#FFFEFC 0%,#FFFCF8 68%,#F1F5ED 100%) !important; }
.category-card:nth-child(4n+4) { border-left-color: #C5A05F !important; background: linear-gradient(145deg,#FFFEFC 0%,#FFFCF8 68%,#F8F3E8 100%) !important; }
.category-card::before {
  content: "" !important;
  display: block !important;
  position: absolute !important;
  top: 0 !important; left: 0 !important; right: 0 !important;
  height: 4px !important;
  background: linear-gradient(90deg,#7896A8 0%,#B8CCD6 48%,rgba(184,204,214,0) 100%) !important;
  border-radius: 17px 17px 0 0 !important;
}
.category-card:nth-child(4n+2)::before { background: linear-gradient(90deg,#C47E6C,#E5BFB1,transparent) !important; }
.category-card:nth-child(4n+3)::before { background: linear-gradient(90deg,#8B9D7B,#C8D5BC,transparent) !important; }
.category-card:nth-child(4n+4)::before { background: linear-gradient(90deg,#C5A05F,#E8D5A8,transparent) !important; }
.category-card::after { width: 125px !important; height: 125px !important; top: -66px !important; right: -47px !important; border-width: 17px !important; opacity: .34 !important; }
.category-card:hover {
  transform: translateY(-4px) !important;
  border-color: #C8D7DE !important;
  box-shadow: 0 13px 26px rgba(75,42,36,.11) !important;
}
.category-card-top { align-items: center !important; gap: 13px !important; padding: 2px 0 15px !important; border-bottom: 1px solid #E9DED6 !important; }
.category-symbol {
  width: 48px !important; height: 48px !important; flex-basis: 48px !important;
  border: 1px solid #D1E0E8 !important; border-radius: 15px !important;
  background: linear-gradient(145deg,#EDF4F7,#DCE8EF) !important;
  color: #52768C !important; font-size: 20px !important;
  box-shadow: 0 5px 11px rgba(82,118,140,.12) !important;
}
.category-card:nth-child(4n+2) .category-symbol { background: linear-gradient(145deg,#FAEFEB,#F0DDD6) !important; border-color:#EAD1C8 !important; color:#B56D5B !important; }
.category-card:nth-child(4n+3) .category-symbol { background: linear-gradient(145deg,#F0F4EB,#E1E9DA) !important; border-color:#D3DEC9 !important; color:#687D5D !important; }
.category-card:nth-child(4n+4) .category-symbol { background: linear-gradient(145deg,#F8F2E4,#EFE4C9) !important; border-color:#E8D8B4 !important; color:#9A783D !important; }
.category-id { color:#8B9DA7 !important; font-size:8px !important; letter-spacing:1px !important; }
.category-name { font-size:16px !important; font-weight:900 !important; letter-spacing:-.2px !important; }
.category-description {
  min-height: 55px !important;
  margin: 11px 0 13px !important;
  padding: 11px 13px !important;
  border-left: 2px solid #C7D6DE !important;
  border-radius: 0 9px 9px 0 !important;
  background: rgba(238,244,246,.62) !important;
  color: #786B63 !important;
  font-size: 10.5px !important;
  line-height: 1.65 !important;
}
.category-card:nth-child(4n+2) .category-description { border-left-color:#D9A99A !important; background:rgba(249,239,235,.72) !important; }
.category-card:nth-child(4n+3) .category-description { border-left-color:#B5C3A8 !important; background:rgba(241,245,237,.78) !important; }
.category-card:nth-child(4n+4) .category-description { border-left-color:#D9C28E !important; background:rgba(249,245,233,.78) !important; }
.usage-row { gap:10px !important; margin-bottom:14px !important; }
.usage-chip {
  min-height: 49px !important; padding: 9px 12px !important;
  border: 1px solid #DCE6EB !important; border-radius: 11px !important;
  background: linear-gradient(135deg,#EDF3F6,#F6F9FA) !important;
  box-shadow: inset 0 1px 0 rgba(255,255,255,.9) !important;
}
.usage-chip.provider { border-color:#EADBD3 !important; background:linear-gradient(135deg,#F8EFEB,#FCF7F3) !important; }
.usage-chip i { font-size:15px !important; }
.usage-chip span { font-size:8px !important; letter-spacing:.8px !important; }
.usage-chip strong { font-size:13px !important; }
.card-actions {
  padding-top: 13px !important;
  border-top: 1px dashed #E3D8D0 !important;
}
.btn-edit,.btn-delete,.btn-in-use { min-height:33px !important; padding:8px 12px !important; border-radius:9px !important; }
.btn-edit { background:linear-gradient(135deg,#E6EFF4,#DCE8EE) !important; color:#4E7085 !important; }
.btn-edit:hover { background:#D1E1E9 !important; }
.btn-in-use { background:#F3EAE4 !important; color:#80695D !important; border:1px solid #E6D5CA !important; }
@media(max-width:600px) {
 .category-card { padding:16px !important; }
 .category-description { min-height:0 !important; }
}
</style>



<style id="manage-categories-bold-colour-background">
/* Bolder, more colourful page backdrop. Decorative only: keeps all content and layout intact. */
html, body {
    background-color: #E9E5EA !important;
}
body {
    background-image:
        radial-gradient(ellipse 48rem 34rem at -7% 18%, rgba(196, 45, 121, .30) 0%, rgba(196, 45, 121, .13) 42%, transparent 74%),
        radial-gradient(ellipse 43rem 34rem at 105% 24%, rgba(36, 91, 145, .30) 0%, rgba(36, 91, 145, .13) 45%, transparent 76%),
        radial-gradient(ellipse 40rem 30rem at 78% 105%, rgba(125, 137, 101, .25) 0%, rgba(125, 137, 101, .10) 48%, transparent 78%),
        radial-gradient(ellipse 30rem 24rem at 24% 92%, rgba(222, 151, 82, .20) 0%, transparent 74%),
        linear-gradient(135deg, #F4E9EF 0%, #E9EDF3 48%, #F2E9DF 100%) !important;
    background-attachment: fixed !important;
    background-repeat: no-repeat !important;
}
/* Soft colour halos sit behind the workspace, not over its controls. */
body::before {
    content: "" !important;
    position: fixed !important;
    inset: 0 !important;
    z-index: -1 !important;
    pointer-events: none !important;
    background:
        radial-gradient(circle at 7% 43%, rgba(194, 47, 119, .12) 0 3px, transparent 4px),
        radial-gradient(circle at 94% 58%, rgba(36, 91, 145, .13) 0 4px, transparent 5px),
        radial-gradient(circle at 63% 91%, rgba(197, 160, 95, .13) 0 3px, transparent 4px);
    background-size: 34px 34px, 42px 42px, 38px 38px;
    opacity: .55;
}
.page-shell {
    position: relative !important;
    isolation: isolate !important;
}
.page-shell::before {
    content: "" !important;
    position: absolute !important;
    z-index: -1 !important;
    pointer-events: none !important;
    top: 4px !important;
    left: -3.5vw !important;
    width: calc(100% + 7vw) !important;
    height: calc(100% - 12px) !important;
    border-radius: 34px !important;
    background: linear-gradient(135deg, rgba(255,255,255,.24), rgba(255,255,255,.04) 55%, rgba(255,255,255,.18)) !important;
    box-shadow: inset 0 1px 0 rgba(255,255,255,.42) !important;
}
@media (max-width: 850px) {
    body { background-attachment: scroll !important; }
    .page-shell::before { left: -2vw !important; width: calc(100% + 4vw) !important; }
}
</style>


<style id="manage-categories-compact-card-sizing">
/* Compact category cards: keep the bold colour treatment while removing unused vertical space. */
.category-grid {
    align-items: start !important;
    grid-auto-rows: auto !important;
    gap: 13px !important;
}
.category-card {
    min-height: 0 !important;
    height: auto !important;
    padding: 14px 15px !important;
    border-radius: 15px !important;
}
.category-card-top {
    gap: 10px !important;
    padding: 0 0 10px !important;
}
.category-symbol {
    width: 40px !important;
    height: 40px !important;
    flex-basis: 40px !important;
    border-radius: 12px !important;
    font-size: 17px !important;
}
.category-id { font-size: 7px !important; }
.category-name { font-size: 14px !important; line-height: 1.25 !important; }
.category-description {
    min-height: 0 !important;
    margin: 8px 0 10px !important;
    padding: 8px 10px !important;
    font-size: 10px !important;
    line-height: 1.45 !important;
}
.usage-row {
    gap: 8px !important;
    margin-bottom: 10px !important;
}
.usage-chip {
    min-height: 40px !important;
    padding: 7px 9px !important;
    border-radius: 9px !important;
}
.usage-chip i { font-size: 13px !important; }
.usage-chip span { font-size: 7px !important; }
.usage-chip strong { font-size: 12px !important; }
.card-actions {
    gap: 7px !important;
    padding-top: 9px !important;
}
.btn-edit, .btn-delete, .btn-in-use {
    min-height: 29px !important;
    padding: 6px 10px !important;
    font-size: 9px !important;
}
@media (max-width: 600px) {
    .category-card { padding: 13px !important; }
    .category-description { min-height: 0 !important; }
}
</style>

</body>

</html>

<?php

if ($categories instanceof mysqli_result) {

    $categories->free();

}

$conn->close();

?>

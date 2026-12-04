
<?php
require_once "config/database.php";

$errors = [];
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $full_name = trim($_POST["full_name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone_number = trim($_POST["phone_number"] ?? "");
    $role = $_POST["role"] ?? "";
    $password = $_POST["password"] ?? "";
    $confirm_password = $_POST["confirm_password"] ?? "";
    $terms = $_POST["terms"] ?? "";

    if (
        $full_name === "" ||
        $email === "" ||
        $phone_number === "" ||
        $role === "" ||
        $password === "" ||
        $confirm_password === ""
    ) {
        $errors[] = "Please complete all required fields.";
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if (!in_array($role, ["customer", "provider"], true)) {
        $errors[] = "Please select a valid account role.";
    }

    if (strlen($password) < 8) {
        $errors[] = "Password must contain at least 8 characters.";
    }

    if ($password !== $confirm_password) {
        $errors[] = "Passwords do not match.";
    }

    if ($terms !== "1") {
        $errors[] = "Please agree to the Terms & Conditions.";
    }

    if (empty($errors)) {

        try {

            $conn->begin_transaction();

            $check = $conn->prepare(
                "SELECT user_id FROM user WHERE email = ?"
            );

            $check->bind_param("s", $email);
            $check->execute();
            $check->store_result();

            if ($check->num_rows > 0) {

                $errors[] = "This email address is already registered.";

                $check->close();
                $conn->rollback();

            } else {

                $check->close();

                $password_hash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // Insert user information
                $stmt = $conn->prepare(
                    "INSERT INTO user
                    (full_name, email, password_hash, phone_number, role)
                    VALUES (?, ?, ?, ?, ?)"
                );

                $stmt->bind_param(
                    "sssss",
                    $full_name,
                    $email,
                    $password_hash,
                    $phone_number,
                    $role
                );

                $stmt->execute();

                $user_id = $conn->insert_id;

                $stmt->close();

                // Create Customer Profile
                if ($role === "customer") {

                    $profile = $conn->prepare(
                        "INSERT INTO customer (user_id)
                         VALUES (?)"
                    );

                    $profile->bind_param("i", $user_id);
                    $profile->execute();
                    $profile->close();

                }

                // Create Service Provider Profile
                elseif ($role === "provider") {

                    $verification_status = "pending";
                    $service_area = "Not provided";
                    $availability = "Not set";

                    $profile = $conn->prepare(
                        "INSERT INTO provider
                        (user_id, verification_status, service_area, availability)
                        VALUES (?, ?, ?, ?)"
                    );

                    $profile->bind_param(
                        "isss",
                        $user_id,
                        $verification_status,
                        $service_area,
                        $availability
                    );

                    $profile->execute();
                    $profile->close();

                }

                $conn->commit();

                $success = "Your account has been created successfully! You can now log in.";
            }

        } catch (mysqli_sql_exception $e) {

            $conn->rollback();

            error_log("Registration Error: " . $e->getMessage());

            $errors[] = "Unable to create your account. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Sign Up | EaseHome</title>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
          rel="stylesheet">

    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800&display=swap"
          rel="stylesheet">

    <style>

        /* =====================================
           EASEHOME COLOUR PALETTE
        ===================================== */

        :root {
            --cream: #F5EEE5;
            --ivory: #FFFAF0;
            --olive: #4B281E;
            --green: #8A5A46;
            --yellow: #C1BC77;
            --pink: #F7DDD5;
            --brown: #55291F;
            --muted: #8B7772;
            --border: #EAE1DC;
        }

        * {
            box-sizing: border-box;
        }

        body.register-page {
            margin: 0;
            min-height: 100vh;
            font-family: 'Nunito', sans-serif;
            color: var(--brown);
            background: var(--cream);
        }

        /* =====================================
           DECORATIVE BACKGROUND
        ===================================== */

        .register-page {
            position: relative;
            isolation: isolate;
            min-height: 100vh;
            overflow-x: hidden;

            background:
                radial-gradient(
                    circle at 8% 15%,
                    rgba(193,188,119,0.22),
                    transparent 23%
                ),
                radial-gradient(
                    circle at 92% 85%,
                    rgba(247,221,213,0.75),
                    transparent 27%
                ),
                repeating-linear-gradient(
                    90deg,
                    rgba(255,250,240,0.22) 0px,
                    rgba(255,250,240,0.22) 35px,
                    rgba(247,221,213,0.13) 35px,
                    rgba(247,221,213,0.13) 70px
                ),
                var(--cream);
        }

        .register-page::before,
        .register-page::after {
            content: "";
            position: fixed;
            border-radius: 50%;
            pointer-events: none;
            z-index: -1;
        }

        .register-page::before {
            width: 360px;
            height: 360px;
            top: -190px;
            left: -100px;
            background: rgba(75,40,30,0.12);
        }

        .register-page::after {
            width: 420px;
            height: 420px;
            right: -150px;
            bottom: -240px;
            background: rgba(247,221,213,0.58);
        }

        /* =====================================
           REGISTRATION CONTAINER
        ===================================== */

        .register-page .container {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: none;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 28px 16px !important;
        }

        /* =====================================
           EASEHOME LOGO
        ===================================== */

        .register-header {
            display: none;
        }

        .register-brand {
            display: inline-flex;
            align-items: center;
            gap: 7px;

            color: var(--olive);
            font-family: 'Caveat', cursive;
            font-size: 34px;
            font-weight: 700;

            text-decoration: none;
            transition: 0.2s ease;
        }

        .register-brand:hover {
            color: var(--brown);
        }

        .register-brand i {
            color: var(--green);
            font-size: 23px;
        }

        /* =====================================
           REGISTRATION CARD
        ===================================== */

        .register-card {
            position: relative;
            z-index: 2;

            width: min(700px, calc(100% - 24px));
            max-width: 700px;
            padding: 22px 34px !important;

            background: rgba(255,250,240,0.97);
            border: 1px solid rgba(75,40,30,0.16);
            border-radius: 20px;

            box-shadow: 0 18px 45px rgba(75,40,30,0.16);
            overflow: hidden;
        }

        /* Decorative card sparkle */
        .register-card::before {
            content: "✦";
            position: absolute;
            top: 13px;
            right: 20px;
            font-size: 23px;
            color: rgba(138,90,70,0.25);
            pointer-events: none;
        }

        /* =====================================
           REGISTRATION HEADING
        ===================================== */

        .register-card .text-center.mb-4 {
            margin-bottom: 8px !important;
        }

        .register-logo {
            color: var(--olive);
            font-family: 'Caveat', cursive;
            font-size: 31px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .register-card h3 {
            color: var(--brown);
            font-family: 'Caveat', cursive;
            font-size: 32px;
            font-weight: 700;
            margin-top: 5px;
            margin-bottom: 5px;
        }

        .register-card .text-muted {
            color: var(--muted) !important;
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            margin-bottom: 0;
        }

        /* =====================================
           FORM LABELS AND INPUTS
        ===================================== */

        .register-card .mb-3 {
            margin-bottom: 5px !important;
        }

        .register-card .form-label {
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 3px;
        }

        .register-card .form-control,
        .register-card .form-select {
            height: 34px;
            padding: 5px 10px;

            color: var(--brown);
            background-color: #FFFFFF;

            border: 1px solid #E5D9CB;
            border-radius: 9px;

            font-family: 'Nunito', sans-serif;
            font-size: 12px;
        }

        .register-card .form-control::placeholder {
            color: #A4938A;
        }

        .register-card .form-control:focus,
        .register-card .form-select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(138,90,70,0.16);
        }

        .register-card small {
            color: var(--muted) !important;
            font-size: 11px;
        }

        /* =====================================
           TERMS AND CONDITIONS
        ===================================== */

        .register-card .form-check {
            margin-bottom: 7px !important;
        }

        .register-card .form-check-label {
            color: var(--brown);
            font-family: 'Nunito', sans-serif;
            font-size: 11px;
        }

        .register-card .form-check-input {
            border-color: #B9AE9D;
            cursor: pointer;
        }

        .register-card .form-check-input:checked {
            background-color: var(--olive);
            border-color: var(--olive);
        }

        .register-card .form-check-input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(138,90,70,0.16);
        }

        /* =====================================
           CREATE ACCOUNT BUTTON
        ===================================== */

        .register-btn {
            width: 100%;
            padding: 7px 10px;

            background: var(--olive);
            color: #FFFFFF;

            border: 1px solid var(--olive);
            border-radius: 9px;

            font-family: 'Nunito', sans-serif;
            font-size: 13px;
            font-weight: 800;

            transition: 0.2s ease;
        }

        .register-btn:hover {
            background: var(--green);
            border-color: var(--green);
            color: #FFFFFF;
            transform: translateY(-1px);
        }

        /* =====================================
           LOGIN LINK
        ===================================== */

        .register-card .text-center.mt-4 {
            margin-top: 7px !important;
        }

        .register-card .text-center p {
            color: var(--brown);
            font-size: 13px;
        }

        .register-link {
            color: var(--green);
            font-weight: 800;
            text-decoration: none;
        }

        .register-link:hover {
            color: var(--olive);
            text-decoration: underline;
        }

        /* =====================================
           ERROR AND SUCCESS MESSAGES
        ===================================== */

        .register-card .alert {
            padding: 9px 12px;
            margin-bottom: 12px;
            font-size: 12px;
            border-radius: 8px;
        }

        .register-card .alert ul {
            padding-left: 18px;
        }

        .register-card .alert-danger {
            color: #783F38;
            background: #FCEAE5;
            border-color: #F1CFC5;
        }

        .register-card .alert-success {
            color: #55291F;
            background: #F3E6DC;
            border-color: #E4CDBD;
        }

        /* =====================================
           DECORATIVE WAVES
        ===================================== */

        .register-wave {
            position: fixed;
            bottom: -100px;
            left: -10%;

            width: 120%;
            height: 230px;

            border-radius: 50% 50% 0 0;

            pointer-events: none;
            z-index: 0;
        }

        .register-wave-one {
            background: var(--pink);
            transform: rotate(-5deg);
            bottom: -115px;
            opacity: 0.85;
        }

        .register-wave-two {
            background: var(--yellow);
            transform: rotate(5deg);
            bottom: -155px;
            opacity: 0.48;
        }

        .register-wave-three {
            background: var(--green);
            transform: rotate(-2deg);
            bottom: -195px;
            opacity: 0.22;
        }

        /* =====================================
           DESKTOP LAYOUT
        ===================================== */

        @media (min-width: 769px) {

            .register-page .container {
                min-height: 100vh;
                padding: 28px 16px !important;
            }

            .register-header {
                display: none;
            }

            .register-card {
                width: min(700px, calc(100% - 24px));
                max-width: 700px;
                padding: 22px 34px !important;
            }
        }

        /* =====================================
           RESPONSIVE DESIGN
        ===================================== */

        @media (max-width: 768px) {

            .register-page .container {
                min-height: 100vh;
                padding: 22px 12px !important;
            }

            .register-header {
                margin-bottom: 10px;
            }

            .register-brand {
                font-size: 30px;
            }

            .register-card {
                width: 100%;
                max-width: 620px;
                padding: 22px 20px !important;
            }

            .register-card h3 {
                font-size: 29px;
            }

            .register-card .form-control,
            .register-card .form-select {
                height: 40px;
                font-size: 13px;
            }

            .register-wave {
                height: 160px;
            }

            .register-page::before {
                width: 220px;
                height: 220px;
                top: -120px;
                left: -100px;
            }

            .register-page::after {
                width: 250px;
                height: 250px;
                right: -100px;
                bottom: -140px;
            }
        }

/* =====================================
   SIGNUP BACKGROUND
   MATCH LOGIN PAGE EXACTLY
===================================== */

body.register-page {
    background:
        linear-gradient(
            rgba(245, 238, 229, 0.08),
            rgba(245, 238, 229, 0.08)
        ),
        url("assets/images/easehome-login-bg.png") center / cover no-repeat fixed;
}

/* Soft decorative circles */
body.register-page::before {
    width: 360px;
    height: 360px;
    top: -190px;
    left: -100px;
    background: rgba(75, 40, 30, 0.10);
}

body.register-page::after {
    width: 420px;
    height: 420px;
    bottom: -240px;
    right: -120px;
    background: rgba(247, 221, 213, 0.55);
}

/* Remove the strong bottom waves */
.register-wave {
    display: none !important;
}

/* Keep signup card soft and visible */
.register-card {
    background: rgba(255, 250, 240, 0.97);
    border: 1px solid rgba(75, 40, 30, 0.12);
    box-shadow: 0 20px 55px rgba(75, 40, 30, 0.16);
}

/* Mobile background */
@media (max-width: 650px) {
    body.register-page::before {
        width: 220px;
        height: 220px;
        top: -120px;
        left: -100px;
    }

    body.register-page::after {
        width: 250px;
        height: 250px;
        bottom: -140px;
        right: -100px;
    }
}

    
        @media (min-width: 769px) and (max-height: 820px) {
            .register-page .container {
                min-height: 100vh;
                padding-top: 18px !important;
                padding-bottom: 18px !important;
            }

            .register-card {
                padding-top: 18px !important;
                padding-bottom: 18px !important;
            }
        }

    </style>

</head>

<body class="register-page">

    <!-- =====================================
         DECORATIVE BACKGROUND WAVES
    ====================================== -->

    <div class="register-wave register-wave-one"></div>
    <div class="register-wave register-wave-two"></div>
    <div class="register-wave register-wave-three"></div>

    <!-- =====================================
         REGISTRATION CONTAINER
    ====================================== -->

    <div class="container py-3">

        <!-- EASEHOME LOGO -->

        <div class="register-header">

            <a href="index.php" class="register-brand">
                <i class="bi bi-house-heart-fill"></i>
                EaseHome
            </a>

        </div>

        <!-- =================================
             REGISTRATION CARD
        ================================== -->

        <div class="register-card mx-auto">

            <!-- HEADING -->

            <div class="text-center mb-4">

                <h2 class="register-logo">
                    <i class="bi bi-house-heart-fill"></i>
                    EaseHome
                </h2>

                <h3>
                    Create Your Account
                </h3>

                <p class="text-muted">
                    Join EaseHome and make home maintenance easier.
                </p>

            </div>

            <!-- ERROR MESSAGES -->

            <?php if (!empty($errors)): ?>

                <div class="alert alert-danger">

                    <ul class="mb-0">

                        <?php foreach ($errors as $error): ?>

                            <li>
                                <?= htmlspecialchars($error) ?>
                            </li>

                        <?php endforeach; ?>

                    </ul>

                </div>

            <?php endif; ?>

            <!-- SUCCESS MESSAGE -->

            <?php if ($success !== ""): ?>

                <div class="alert alert-success">

                    <?= htmlspecialchars($success) ?>

                    <a href="login.php">
                        Log in here
                    </a>.

                </div>

            <?php endif; ?>

            <!-- =================================
                 REGISTRATION FORM
            ================================== -->

            <form method="POST" action="">

                <!-- FULL NAME -->

                <div class="mb-3">

                    <label for="full_name" class="form-label">
                        Full Name
                    </label>

                    <input
                        type="text"
                        class="form-control"
                        id="full_name"
                        name="full_name"
                        placeholder="Enter your full name"
                        value="<?= htmlspecialchars($_POST["full_name"] ?? "") ?>"
                        required
                    >

                </div>

                <!-- EMAIL ADDRESS -->

                <div class="mb-3">

                    <label for="email" class="form-label">
                        Email Address
                    </label>

                    <input
                        type="email"
                        class="form-control"
                        id="email"
                        name="email"
                        placeholder="Enter your email address"
                        value="<?= htmlspecialchars($_POST["email"] ?? "") ?>"
                        required
                    >

                </div>

                <!-- PHONE NUMBER -->

                <div class="mb-3">

                    <label for="phone_number" class="form-label">
                        Phone Number
                    </label>

                    <input
                        type="tel"
                        class="form-control"
                        id="phone_number"
                        name="phone_number"
                        placeholder="e.g. 0123456789"
                        value="<?= htmlspecialchars($_POST["phone_number"] ?? "") ?>"
                        required
                    >

                </div>

                <!-- ACCOUNT ROLE -->

                <div class="mb-3">

                    <label for="role" class="form-label">
                        Register As
                    </label>

                    <select
                        class="form-select"
                        id="role"
                        name="role"
                        required
                    >

                        <option value="" disabled
                            <?= empty($_POST["role"]) ? "selected" : "" ?>>
                            Select your role
                        </option>

                        <option value="customer"
                            <?= (($_POST["role"] ?? "") === "customer") ? "selected" : "" ?>>
                            Customer
                        </option>

                        <option value="provider"
                            <?= (($_POST["role"] ?? "") === "provider") ? "selected" : "" ?>>
                            Service Provider
                        </option>

                    </select>

                </div>

                <!-- PASSWORD -->

                <div class="mb-3">

                    <label for="password" class="form-label">
                        Password
                    </label>

                    <input
                        type="password"
                        class="form-control"
                        id="password"
                        name="password"
                        placeholder="Create a password"
                        minlength="8"
                        required
                    >

                    <small class="text-muted">
                        Password must contain at least 8 characters.
                    </small>

                </div>

                <!-- CONFIRM PASSWORD -->

                <div class="mb-3">

                    <label for="confirm_password" class="form-label">
                        Confirm Password
                    </label>

                    <input
                        type="password"
                        class="form-control"
                        id="confirm_password"
                        name="confirm_password"
                        placeholder="Re-enter your password"
                        minlength="8"
                        required
                    >

                </div>

                <!-- TERMS AND CONDITIONS -->

                <div class="form-check mb-4">

                    <input
                        class="form-check-input"
                        type="checkbox"
                        id="terms"
                        name="terms"
                        value="1"
                        required
                        <?= (($_POST["terms"] ?? "") === "1") ? "checked" : "" ?>
                    >

                    <label class="form-check-label" for="terms">
                        I agree to the Terms & Conditions and Privacy Policy.
                    </label>

                </div>

                <!-- SUBMIT BUTTON -->

                <button type="submit" class="btn register-btn w-100">
                    Create Account
                </button>

            </form>

            <!-- LOGIN LINK -->

            <div class="text-center mt-4">

                <p class="mb-0">

                    Already have an account?

                    <a href="login.php" class="register-link">
                        Log In
                    </a>

                </p>

            </div>

        </div>

    </div>

    <!-- BOOTSTRAP JAVASCRIPT -->

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

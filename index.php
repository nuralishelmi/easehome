
<?php
require_once "config/database.php";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>EaseHome | Home Maintenance Services</title>

    <!-- Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@400;500;600;700&family=Nunito:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="assets/css/style.css">

    <style>
        /* =====================================
           EASEHOME COLOUR PALETTE
        ===================================== */

        :root {
            --eh-cream: #F5EEE5;
            --eh-ivory: #FFFAF0;
            --eh-olive: #65613F;
            --eh-green: #8D8B4C;
            --eh-yellow: #C1BC77;
            --eh-pink: #F7DDD5;
            --eh-brown: #6B403B;
            --eh-muted: #8B7772;
            --eh-border: #EAE1DC;
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
            scroll-padding-top: 90px;
        }

        body {
            margin: 0;
            font-family: 'Nunito', sans-serif;
            color: var(--eh-brown);
            background: var(--eh-cream);
        }

        section[id],
        footer[id] {
            scroll-margin-top: 90px;
        }

        /* =====================================
           STICKY NAVIGATION
        ===================================== */

        .landing-header {
            position: sticky;
            top: 0;
            width: 100%;
            z-index: 1050;
            background: rgba(255,250,240,0.97) !important;
            box-shadow: 0 2px 12px rgba(101,97,63,0.08) !important;
            backdrop-filter: blur(12px);
        }

        .landing-header nav,
        .landing-header .navbar {
            background: transparent !important;
            font-family: 'Nunito', sans-serif;
        }

        .landing-header .navbar-brand,
        .landing-header .brand,
        .landing-header a.navbar-brand {
            color: var(--eh-olive) !important;
            font-family: 'Caveat', cursive !important;
            font-size: 32px !important;
            font-weight: 700 !important;
        }

        .landing-header .nav-link,
        .landing-header nav a,
        .landing-header .navbar a:not(.btn) {
            color: var(--eh-brown) !important;
            font-weight: 700;
            transition: color 0.2s ease;
        }

        .landing-header .nav-link:hover,
        .landing-header nav a:hover {
            color: var(--eh-green) !important;
        }

        .landing-header .btn,
        .landing-header .navbar .btn {
            border-radius: 10px !important;
            font-weight: 800;
        }

        /* =====================================
           MAIN BACKGROUND
        ===================================== */

        main {
            position: relative;
            isolation: isolate;
            overflow: hidden;

            background:
                radial-gradient(
                    circle at 8% 12%,
                    rgba(193,188,119,0.16),
                    transparent 23%
                ),
                radial-gradient(
                    circle at 92% 55%,
                    rgba(247,221,213,0.42),
                    transparent 28%
                ),
                repeating-linear-gradient(
                    90deg,
                    rgba(255,250,240,0.20) 0px,
                    rgba(255,250,240,0.20) 35px,
                    rgba(247,221,213,0.12) 35px,
                    rgba(247,221,213,0.12) 70px
                ),
                var(--eh-cream);
        }

        /* =====================================
           HERO SECTION
        ===================================== */

        .hero-section {
            position: relative;
            min-height: 650px;
            display: flex;
            align-items: center;
            padding: 76px 0 88px;
            background: transparent !important;
        }

        .hero-section::before {
            content: "";
            position: absolute;
            width: 470px;
            height: 470px;
            right: -150px;
            top: 35px;
            border-radius: 50%;
            background: radial-gradient(
                circle,
                rgba(193,188,119,0.20),
                rgba(193,188,119,0) 70%
            );
            pointer-events: none;
        }

        .hero-section::after {
            content: "";
            position: absolute;
            width: 300px;
            height: 300px;
            left: -130px;
            bottom: -100px;
            border-radius: 50%;
            background: radial-gradient(
                circle,
                rgba(247,221,213,0.38),
                rgba(247,221,213,0) 70%
            );
            pointer-events: none;
        }

        .hero-content {
            position: relative;
            z-index: 2;
            padding-right: 22px;
        }

        .hero-badge,
        .about-label {
            display: inline-block;
            color: var(--eh-olive) !important;
            background: rgba(193,188,119,0.25) !important;
            border: 1px solid rgba(141,139,76,0.18);
            border-radius: 30px;
            padding: 8px 15px;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 0.5px;
        }

        .hero-content h1 {
            max-width: 610px;
            color: var(--eh-brown) !important;
            font-family: 'Caveat', cursive !important;
            font-size: clamp(42px, 5vw, 62px);
            font-weight: 700;
            line-height: 1.04;
            letter-spacing: -0.8px;
            margin: 18px 0;
        }

        .hero-content h1 .hero-highlight {
            color: var(--eh-green);
            display: inline-block;
        }

        .hero-content p {
            color: var(--eh-muted) !important;
            font-size: 15px;
            line-height: 1.85;
            max-width: 540px;
        }

        .hero-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 25px;
        }

        .btn-primary-custom {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 12px 22px;
            color: #FFFFFF !important;
            background: var(--eh-olive) !important;
            border: 1px solid var(--eh-olive) !important;
            border-radius: 11px;
            font-weight: 800;
            transition: 0.2s ease;
            text-decoration: none;
        }

        .btn-primary-custom:hover {
            color: #FFFFFF !important;
            background: var(--eh-green) !important;
            border-color: var(--eh-green) !important;
            transform: translateY(-2px);
        }

        .btn-outline-custom {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px 22px;
            color: var(--eh-olive) !important;
            background: rgba(255,250,240,0.65) !important;
            border: 1px solid var(--eh-olive) !important;
            border-radius: 11px;
            font-weight: 800;
            transition: 0.2s ease;
            text-decoration: none;
        }

        .btn-outline-custom:hover {
            color: #FFFFFF !important;
            background: var(--eh-olive) !important;
        }

        /* Hero feature highlights */

        .hero-proof-points {
            display: flex;
            flex-wrap: wrap;
            gap: 18px 22px;
            margin-top: 28px;
            padding-top: 20px;
            border-top: 1px solid rgba(107,64,59,0.12);
        }

        .hero-proof-item {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: var(--eh-muted);
            font-size: 12px;
            font-weight: 800;
        }

        .hero-proof-item i {
            color: var(--eh-green);
            font-size: 16px;
        }

        /* Hero image container */

        .hero-image {
            position: relative;
            isolation: isolate;
            z-index: 2;
            padding: 12px 12px 12px 28px;
        }

        /* Decorative border behind image */

        .hero-image::before {
            content: "";
            position: absolute;
            z-index: 0;
            inset: 34px 0 0 54px;
            border: 1px solid rgba(141,139,76,0.30);
            border-radius: 30px;
            transform: rotate(3deg);
            pointer-events: none;
        }

        /* Main photograph */

        .hero-image img {
            display: block;
            position: relative;
            z-index: 1;
            width: 100%;
            height: 455px;
            max-height: none;
            object-fit: cover;
            object-position: center;
            border-radius: 28px;
            box-shadow: 0 22px 48px rgba(75,61,43,0.18);
        }

        /* Top floating label */

        .hero-image-tag {
            position: absolute;
            z-index: 5;
            top: 30px;
            right: 28px;
            padding: 9px 14px;
            color: var(--eh-olive);
            background: rgba(255,250,240,0.94);
            border: 1px solid rgba(101,97,63,0.12);
            border-radius: 30px;
            box-shadow: 0 8px 20px rgba(75,61,43,0.10);
            font-size: 11px;
            font-weight: 900;
            letter-spacing: 0.3px;
        }

        .hero-image-tag i {
            margin-right: 5px;
            color: var(--eh-green);
        }

        /* Floating message card */

        .hero-photo-note {
            position: absolute;
            z-index: 5;
            left: -5px;
            bottom: 35px;
            display: flex;
            align-items: center;
            gap: 10px;
            max-width: 245px;
            padding: 13px 17px;
            color: var(--eh-brown);
            background: var(--eh-ivory);
            border: 1px solid rgba(101,97,63,0.10);
            border-radius: 15px;
            box-shadow: 0 12px 28px rgba(75,61,43,0.13);
            font-size: 12px;
            font-weight: 800;
        }

        .hero-photo-note i {
            color: var(--eh-green);
            font-size: 23px;
            flex-shrink: 0;
        }

        /* =====================================
           SECTION HEADINGS
        ===================================== */

        .section-heading,
        .how-intro {
            margin-bottom: 34px;
        }

        .section-heading h2,
        .how-intro h2,
        .about-section h2 {
            color: var(--eh-brown) !important;
            font-family: 'Caveat', cursive !important;
            font-size: clamp(36px, 4vw, 48px);
            font-weight: 700;
            line-height: 1.1;
        }

        .section-heading p,
        .how-intro p,
        .about-section p {
            color: var(--eh-muted) !important;
            font-size: 14px;
            line-height: 1.8;
        }

        /* =====================================
           SERVICES SECTION
        ===================================== */

        .services-section {
            position: relative;
            padding: 65px 0 75px;
            background: rgba(255,250,240,0.68) !important;
        }

        .service-card {
            height: 100%;
            min-height: 0;
            display: flex;
            flex-direction: column;
            align-items: stretch;
            gap: 0;
            padding: 0;
            overflow: hidden;
            text-align: center;
            background: var(--eh-ivory) !important;
            border: 1px solid var(--eh-border) !important;
            border-radius: 18px !important;
            box-shadow: 0 8px 22px rgba(101,97,63,0.08);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .service-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 14px 28px rgba(101,97,63,0.11);
        }

        .service-card img {
            display: block;
            width: 100%;
            height: 185px;
            margin: 0;
            padding: 0;
            object-fit: cover;
            object-position: center;
            flex-shrink: 0;
            vertical-align: middle;
            background: transparent;
        }

        .service-card-content {
            min-height: 90px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 7px;
            padding: 15px 12px;
        }

        .service-card h5 {
            color: var(--eh-brown) !important;
            font-size: 14px;
            font-weight: 800;
            margin: 0;
        }

        /* =====================================
           HOW IT WORKS SECTION
        ===================================== */

        .how-it-works-section {
            padding: 75px 0;
            background: transparent !important;
        }

        .how-it-works-container {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            padding: 35px;
            background: var(--eh-olive) !important;
            border-radius: 22px;
            box-shadow: 0 16px 35px rgba(101,97,63,0.13);
        }

        .how-intro {
            flex: 1.15;
            margin: 0;
        }

        .how-intro h2 {
            color: var(--eh-pink) !important;
        }

        .how-intro p {
            color: rgba(255,250,240,0.82) !important;
        }

        .how-step {
            flex: 1;
            position: relative;
            text-align: center;
            padding: 10px 8px;
        }

        .step-number {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 27px;
            height: 27px;
            margin-bottom: 10px;
            color: var(--eh-olive) !important;
            background: var(--eh-yellow) !important;
            border-radius: 50%;
            font-size: 12px;
            font-weight: 800;
        }

        .step-icon {
            width: 55px;
            height: 55px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 12px;
            color: var(--eh-pink) !important;
            background: rgba(247,221,213,0.13) !important;
            border: 1px solid rgba(247,221,213,0.28);
            border-radius: 16px;
            font-size: 25px;
        }

        .how-step h5 {
            color: #FFFFFF !important;
            font-size: 14px;
            font-weight: 800;
        }

        .how-step p {
            color: rgba(255,250,240,0.78) !important;
            font-size: 12px;
            line-height: 1.65;
            margin: 0;
        }

        .step-arrow {
            color: var(--eh-yellow) !important;
            font-size: 20px;
        }

        /* =====================================
           ABOUT SECTION
        ===================================== */

        .about-section {
            padding: 75px 0;
            background: rgba(255,250,240,0.72) !important;
        }

        .about-section h2 {
            margin: 17px 0;
        }

        .about-illustration {
            min-height: 280px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 35px;
            text-align: center;
            color: var(--eh-brown) !important;
            background:
                radial-gradient(
                    circle at 90% 10%,
                    rgba(247,221,213,0.85),
                    transparent 35%
                ),
                var(--eh-pink) !important;
            border: 1px solid rgba(107,64,59,0.07);
            border-radius: 24px;
        }

        .about-illustration > i {
            color: var(--eh-olive) !important;
            font-size: 75px;
            margin-bottom: 15px;
        }

        .about-illustration h4 {
            color: var(--eh-brown) !important;
            font-family: 'Caveat', cursive !important;
            font-size: 32px;
            font-weight: 700;
        }

        .about-illustration p {
            max-width: 300px;
            margin: 0;
        }

        /* =====================================
           FOOTER SECTION
        ===================================== */

        .footer-section {
            padding: 55px 0 18px;
            color: var(--eh-cream) !important;
            background: var(--eh-olive) !important;
        }

        .footer-brand {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 12px;
            color: var(--eh-pink) !important;
            font-family: 'Caveat', cursive !important;
            font-size: 34px;
            font-weight: 700;
            text-decoration: none;
        }

        .footer-description {
            max-width: 330px;
            color: rgba(255,250,240,0.78) !important;
            font-size: 13px;
            line-height: 1.8;
        }

        .footer-section h5 {
            color: var(--eh-pink) !important;
            font-size: 15px;
            font-weight: 800;
            margin-bottom: 17px;
        }

        .footer-links {
            list-style: none;
            padding: 0;
            margin: 0;
        }

        .footer-links li {
            margin-bottom: 10px;
            color: rgba(255,250,240,0.78) !important;
            font-size: 12px;
            line-height: 1.7;
        }

        .footer-links a {
            color: rgba(255,250,240,0.82) !important;
            text-decoration: none;
            transition: color 0.2s ease;
        }

        .footer-links a:hover {
            color: var(--eh-yellow) !important;
        }

        .footer-contact i {
            color: var(--eh-yellow) !important;
            margin-right: 8px;
        }

        .footer-bottom {
            margin-top: 35px;
            padding-top: 17px;
            border-top: 1px solid rgba(255,250,240,0.18);
            text-align: center;
        }

        .footer-bottom p {
            margin: 0;
            color: rgba(255,250,240,0.72) !important;
            font-size: 11px;
        }

        /* =====================================
           RESPONSIVE DESIGN
        ===================================== */

        @media (max-width: 991px) {

            .hero-section {
                min-height: auto;
                padding: 58px 0 68px;
            }

            .hero-image::before {
                inset: 25px 0 0 35px;
            }

            .how-it-works-container {
                flex-wrap: wrap;
                justify-content: center;
            }

            .how-intro {
                flex-basis: 100%;
                text-align: center;
            }

            .how-step {
                min-width: 150px;
            }
        }

        @media (max-width: 575px) {

            .hero-section,
            .services-section,
            .how-it-works-section,
            .about-section {
                padding: 48px 0;
            }

            .hero-content h1 {
                font-size: 43px;
            }

            .hero-proof-points {
                gap: 12px 16px;
                margin-top: 22px;
                padding-top: 16px;
            }

            .hero-proof-item {
                font-size: 11px;
            }

            .hero-image {
                margin-top: 22px;
                padding: 0 8px;
            }

            .hero-image img {
                height: 300px;
                border-radius: 21px;
            }

            .hero-image::before {
                inset: 18px 0 0 25px;
            }

            .hero-image-tag {
                top: 14px;
                right: 18px;
                font-size: 9px;
            }

            .hero-photo-note {
                z-index: 5;
                left: 12px;
                bottom: 18px;
                max-width: 220px;
            }

            .how-it-works-container {
                padding: 25px 18px;
                gap: 12px;
            }

            .how-step {
                flex-basis: 100%;
            }

            .step-arrow {
                display: none;
            }

            .service-card img {
                height: 125px;
            }

            .service-card-content {
                min-height: 78px;
                padding: 12px 8px;
            }

            .footer-section {
                padding-top: 40px;
            }
        }
    </style>
</head>

<body>

    <!-- =====================================
         STICKY HEADER / NAVIGATION
    ===================================== -->

    <div class="landing-header">
        <?php include "includes/header.php"; ?>
    </div>

    <main>

        <!-- =====================================
             HERO SECTION
        ===================================== -->

        <section class="hero-section">
            <div class="container">
                <div class="row align-items-center">

                    <!-- HERO TEXT -->

                    <div class="col-lg-6 hero-content">

                        <span class="hero-badge">
                            Home Maintenance Made Easy
                        </span>

                        <h1>
                            Home Maintenance,<br>
                            Made <span class="hero-highlight">Simple.</span>
                        </h1>

                        <p>
                            From small repairs to essential home services,
                            find the right help and manage your bookings
                            in one convenient place.
                        </p>

                        <div class="hero-buttons">

                            <a href="register.php" class="btn btn-primary-custom">
                                Book a Service
                                <i class="bi bi-arrow-right"></i>
                            </a>

                            <a href="#how-it-works" class="btn btn-outline-custom">
                                Learn More
                            </a>

                        </div>

                        <!-- FEATURE HIGHLIGHTS -->

                        <div class="hero-proof-points">

                            <div class="hero-proof-item">
                                <i class="bi bi-calendar-check"></i>
                                <span>Simple booking</span>
                            </div>

                            <div class="hero-proof-item">
                                <i class="bi bi-tools"></i>
                                <span>Multiple home services</span>
                            </div>

                            <div class="hero-proof-item">
                                <i class="bi bi-house-check"></i>
                                <span>Manage in one place</span>
                            </div>

                        </div>

                    </div>

                    <!-- HERO PHOTO -->

                    <div class="col-lg-6 hero-image">

                        <img
                            src="assets/images/easehome-hero.png"
                            alt="Home maintenance professional repairing a cabinet in a modern living room"
                            class="img-fluid"
                        >

                        <!-- TOP LABEL -->

                        <div class="hero-image-tag">
                            <i class="bi bi-stars"></i>
                            CARE FOR EVERY CORNER
                        </div>

                        <!-- FLOATING MESSAGE -->

                        <div class="hero-photo-note">
                            <i class="bi bi-house-heart-fill"></i>

                            <span>
                                Helping you care for the place
                                you call home.
                            </span>
                        </div>

                    </div>

                </div>
            </div>
        </section>

        <!-- =====================================
             SERVICES SECTION
        ===================================== -->

        <section class="services-section" id="services">
            <div class="container">

                <div class="section-heading text-center">

                    <h2>Our Services</h2>

                    <p>
                        A wide range of home maintenance services
                        to keep your home safe and comfortable.
                    </p>

                </div>

                <div class="row g-4 justify-content-center">

                    <!-- SERVICE 1 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-repair.png"
                                alt="Furniture repair and installation"
                            >

                            <div class="service-card-content">
                                <h5>Repair & Installation</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 2 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-plumbing.png"
                                alt="Plumber repairing pipes under a kitchen sink"
                            >

                            <div class="service-card-content">
                                <h5>Plumbing</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 3 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-electrical.png"
                                alt="Electrician installing a ceiling light"
                            >

                            <div class="service-card-content">
                                <h5>Electrical</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 4 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-painting.png"
                                alt="Painter painting an interior wall"
                            >

                            <div class="service-card-content">
                                <h5>Painting</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 5 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-air-conditioning.png"
                                alt="Technician servicing a wall-mounted air conditioner"
                            >

                            <div class="service-card-content">
                                <h5>Air Conditioning</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 6 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-cleaning.png"
                                alt="Home cleaner wiping a kitchen counter"
                            >

                            <div class="service-card-content">
                                <h5>Home Cleaning</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 7 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-gardening.png"
                                alt="Gardener trimming a green hedge"
                            >

                            <div class="service-card-content">
                                <h5>Gardening & Landscaping</h5>
                            </div>

                        </div>
                    </div>

                    <!-- SERVICE 8 -->

                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="service-card">

                            <img
                                src="assets/images/service-pest-control.png"
                                alt="Pest control professional treating a home"
                            >

                            <div class="service-card-content">
                                <h5>Pest Control</h5>
                            </div>

                        </div>
                    </div>

                </div>
            </div>
        </section>

        <!-- =====================================
             HOW IT WORKS SECTION
        ===================================== -->

        <section class="how-it-works-section" id="how-it-works">
            <div class="container">

                <div class="how-it-works-container">

                    <div class="how-intro">

                        <h2>How It Works</h2>

                        <p>
                            Get your home maintenance done
                            in 3 simple steps.
                        </p>

                    </div>

                    <!-- STEP 1 -->

                    <div class="how-step">

                        <span class="step-number">1</span>

                        <div class="step-icon">
                            <i class="bi bi-calendar-check"></i>
                        </div>

                        <h5>Book a Service</h5>

                        <p>
                            Choose a service and your
                            preferred schedule.
                        </p>

                    </div>

                    <div class="step-arrow">
                        <i class="bi bi-chevron-right"></i>
                    </div>

                    <!-- STEP 2 -->

                    <div class="how-step">

                        <span class="step-number">2</span>

                        <div class="step-icon">
                            <i class="bi bi-person-check"></i>
                        </div>

                        <h5>Get Matched</h5>

                        <p>
                            Be connected with a
                            verified service provider.
                        </p>

                    </div>

                    <div class="step-arrow">
                        <i class="bi bi-chevron-right"></i>
                    </div>

                    <!-- STEP 3 -->

                    <div class="how-step">

                        <span class="step-number">3</span>

                        <div class="step-icon">
                            <i class="bi bi-house-check"></i>
                        </div>

                        <h5>Service Completed</h5>

                        <p>
                            Enjoy a well-maintained
                            and comfortable home.
                        </p>

                    </div>

                </div>
            </div>
        </section>

        <!-- =====================================
             ABOUT SECTION
        ===================================== -->

        <section class="about-section" id="about">
            <div class="container">

                <div class="row align-items-center g-5">

                    <div class="col-lg-6">

                        <span class="about-label">
                            ABOUT EASEHOME
                        </span>

                        <h2>
                            Making Home Maintenance
                            Easier and More Reliable
                        </h2>

                        <p>
                            EaseHome is a home maintenance service management platform
                            that helps homeowners find and connect with suitable service
                            providers for their household maintenance needs.
                        </p>

                        <p>
                            Whether you need plumbing repairs, electrical services,
                            painting, air conditioning maintenance, cleaning or other
                            home improvements. EaseHome provides a convenient platform
                            to submit service requests, receive quotations, manage
                            bookings and keep track of your home maintenance services
                            in one place.
                        </p>

                        <a href="register.php" class="btn btn-primary-custom">
                            Get Started
                            <i class="bi bi-arrow-right"></i>
                        </a>

                    </div>

                    <div class="col-lg-6">

                        <div class="about-illustration">

                            <i class="bi bi-house-heart-fill"></i>

                            <h4>Your Home, Our Priority</h4>

                            <p>
                                Reliable services for a safer
                                and more comfortable home.
                            </p>

                        </div>

                    </div>

                </div>
            </div>
        </section>

        <!-- =====================================
             FOOTER SECTION
        ===================================== -->

        <footer class="footer-section" id="contact">
            <div class="container">

                <div class="row g-4">

                    <!-- BRAND DESCRIPTION -->

                    <div class="col-lg-4 col-md-6">

                        <a href="index.php" class="footer-brand">
                            <i class="bi bi-house-heart-fill"></i>
                            EaseHome
                        </a>

                        <p class="footer-description">
                            Your trusted platform for convenient and
                            reliable home maintenance services.
                            Making home care easier, one service at a time.
                        </p>

                    </div>

                    <!-- QUICK LINKS -->

                    <div class="col-lg-2 col-md-6">

                        <h5>Quick Links</h5>

                        <ul class="footer-links">

                            <li>
                                <a href="index.php">Home</a>
                            </li>

                            <li>
                                <a href="#services">Services</a>
                            </li>

                            <li>
                                <a href="#how-it-works">How It Works</a>
                            </li>

                            <li>
                                <a href="#about">About Us</a>
                            </li>

                        </ul>

                    </div>

                    <!-- OUR SERVICES -->

                    <div class="col-lg-3 col-md-6">

                        <h5>Our Services</h5>

                        <ul class="footer-links">

                            <li>
                                <a href="#services">Repair & Installation</a>
                            </li>

                            <li>
                                <a href="#services">Plumbing</a>
                            </li>

                            <li>
                                <a href="#services">Electrical</a>
                            </li>

                            <li>
                                <a href="#services">Painting</a>
                            </li>

                            <li>
                                <a href="#services">Air Conditioning</a>
                            </li>

                            <li>
                                <a href="#services">Home Cleaning</a>
                            </li>

                            <li>
                                <a href="#services">Gardening & Landscaping</a>
                            </li>

                            <li>
                                <a href="#services">Pest Control</a>
                            </li>

                        </ul>

                    </div>

                    <!-- CONTACT INFORMATION -->

                    <div class="col-lg-3 col-md-6">

                        <h5>Contact Us</h5>

                        <ul class="footer-links footer-contact">

                            <li>
                                <i class="bi bi-house-door"></i>
                                EaseHome Home Maintenance Platform
                            </li>

                            <li>
                                <i class="bi bi-envelope"></i>
                                easehome@gmail.com
                            </li>

                        </ul>

                    </div>

                </div>

                <!-- COPYRIGHT -->

                <div class="footer-bottom">

                    <p>
                        &copy; <?php echo date("Y"); ?>
                        EaseHome. All Rights Reserved.
                    </p>

                </div>

            </div>
        </footer>

    </main>

    <!-- SHARED FOOTER INCLUDE -->
    <?php include "includes/footer.php"; ?>

    <!-- BOOTSTRAP JAVASCRIPT -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>

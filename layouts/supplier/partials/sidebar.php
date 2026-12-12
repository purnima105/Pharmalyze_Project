<div class="dashboard">

    <?php
    $currentPage = basename($_SERVER['PHP_SELF'], '.php');

    $basePath = '/Pharmalyze/layouts/supplier/';
    ?>

    <aside class="sidebar">

        <!-- LOGO -->
        <div class="sidebar-logo">
            <div class="logo-icon">
                <img src="/Pharmalyze/assets/logo.png"
                    alt="Pharmalyze Logo" width="50" height="50">
            </div>

            <div class="logo-text">
                <span>Pharmalyze</span>
            </div>
        </div>

        <!-- MAIN NAVIGATION -->
        <div class="sidebar-section">

            <p class="sidebar-label">MENU</p>

            <a href="<?= $basePath ?>dashboard"
                class="sidebar-link <?= $currentPage == 'dashboard' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-house"></i>
                </span>
                <span class="nav-text">Dashboard</span>
            </a>

            <a href="<?= $basePath ?>inventory"
                class="sidebar-link <?= $currentPage == 'inventory' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-boxes-stacked"></i>
                </span>
                <span class="nav-text">Inventory</span>
            </a>

            <a href="<?= $basePath ?>order.php"
                class="sidebar-link <?= $currentPage == 'orders' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-cart-shopping"></i>
                </span>
                <span class="nav-text">Orders</span>
            </a>

            <a href="<?= $basePath ?>reports.php"
                class="sidebar-link <?= $currentPage == 'reports' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-chart-column"></i>
                </span>
                <span class="nav-text">Reports</span>
            </a>

            <a href="<?= $basePath ?>setting.php"
                class="sidebar-link <?= $currentPage == 'settings' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-gear"></i>
                </span>
                <span class="nav-text">Settings</span>
            </a>

        </div>

        <!-- BOTTOM AREA -->
        <div class="sidebar-bottom">

            <div class="sidebar-divider"></div>

            <p class="sidebar-label">ACCOUNT</p>

            <a href="<?= $basePath ?>profile.php"
                class="sidebar-link profile-link <?= $currentPage == 'profile' ? 'active' : '' ?>">
                <span class="nav-icon">
                    <i class="fa-solid fa-user"></i>
                </span>
                <span class="nav-text">Profile</span>
            </a>

            <a href="/Pharmalyze/auth/logout.php"
                class="sidebar-link logout-link">
                <span class="nav-icon">
                    <i class="fa-solid fa-right-from-bracket"></i>
                </span>
                <span class="nav-text">Logout</span>
            </a>

        </div>

    </aside>
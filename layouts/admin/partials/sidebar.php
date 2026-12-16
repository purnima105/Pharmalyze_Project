<div class="dashboard">

    <?php
    $currentPage = basename($_SERVER['PHP_SELF'], '.php');

    $basePath = '/Pharmalyze/layouts/admin/';
    ?>

    <aside class="sidebar">

        <!-- LOGO -->
        <div class="sidebar-logo">

            <div class="logo-icon">
                <img src="/Pharmalyze/assets/logo.png"
                    alt="Pharmalyze Logo"
                    width="50"
                    height="50">
            </div>

            <div class="logo-text">
                <span>Pharmalyze</span>
            </div>

        </div>

        <!-- MAIN NAVIGATION -->
        <div class="sidebar-section">

            <p class="sidebar-label">MENU</p>

            <!-- DASHBOARD -->
            <a href="<?= $basePath ?>dashboard"
                class="sidebar-link <?= $currentPage == 'dashboard' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-house"></i>
                </span>

                <span class="nav-text">Dashboard</span>

            </a>

            <!-- VERIFICATIONS -->
            <a href="<?= $basePath ?>verifications"
                class="sidebar-link <?= $currentPage == 'verification' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-file-circle-check"></i>
                </span>

                <span class="nav-text">Verification</span>

            </a>

            <!-- USERS -->
            <a href="<?= $basePath ?>users"
                class="sidebar-link <?= $currentPage == 'users' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-users"></i>
                </span>

                <span class="nav-text">Users</span>

            </a>

            <!-- PHARMACIES -->
            <a href="<?= $basePath ?>pharmacies"
                class="sidebar-link <?= $currentPage == 'pharmacies' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-hospital"></i>
                </span>

                <span class="nav-text">Pharmacies</span>

            </a>

            <!-- SUPPLIERS -->
            <a href="<?= $basePath ?>suppliers"
                class="sidebar-link <?= $currentPage == 'suppliers' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-truck-fast"></i>
                </span>

                <span class="nav-text">Suppliers</span>

            </a>

            <!-- SETTINGS -->
            <!-- <a href="<?= $basePath ?>settings"
                class="sidebar-link <?= $currentPage == 'settings' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-gear"></i>
                </span>

                <span class="nav-text">Settings</span>

            </a> -->

        </div>

        <!-- BOTTOM AREA -->
        <div class="sidebar-bottom">

            <div class="sidebar-divider"></div>

            <p class="sidebar-label">ACCOUNT</p>

            <!-- PROFILE -->
            <a href="<?= $basePath ?>profile"
                class="sidebar-link profile-link <?= $currentPage == 'profile' ? 'active' : '' ?>">

                <span class="nav-icon">
                    <i class="fa-solid fa-user"></i>
                </span>

                <span class="nav-text">Profile</span>

            </a>

            <!-- LOGOUT -->
            <a href="/Pharmalyze/auth/logout"
                class="sidebar-link logout-link">

                <span class="nav-icon">
                    <i class="fa-solid fa-right-from-bracket"></i>
                </span>

                <span class="nav-text">Logout</span>

            </a>

        </div>

    </aside>
</div>

<?php

// Run only against an explicitly designated disposable database.
if (getenv('AIRLINE_TEST_ALLOW_WRITES') !== '1' || !getenv('DATABASE_URL')) {
    fwrite(STDERR, "Set DATABASE_URL and AIRLINE_TEST_ALLOW_WRITES=1 for the disposable test database.\n");
    exit(1);
}

require __DIR__ . '/../../library.php';

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new DBManager();
$pdo = $db->getConnection();
check($db->isPostgres(), 'Expected PostgreSQL.');
check($pdo->query('SELECT current_database()')->fetchColumn() === 'airline2026_test', 'Unexpected database name.');
check((int)$pdo->query('SELECT CASE WHEN ssl THEN 1 ELSE 0 END FROM pg_stat_ssl WHERE pid = pg_backend_pid()')->fetchColumn() === 1, 'Expected an SSL connection.');

$username = 'compat_test';
$sessionId = 'cs_test_airline2026_compatibility';
check(!$pdo->query("SELECT 1 FROM \"user\" WHERE username = 'compat_test'")->fetchColumn(), 'Test user already exists.');
check(!$db->getBookingByPaymentSession($sessionId), 'Test booking already exists.');

try {
    $_POST = array(
        'username' => $username, 'password' => 'example', 'email' => 'test@example.test',
        'CreditCardNo' => '', 'PassportNo' => '123456789'
    );
    $_SESSION = array();
    $hasCookie = false;
    $user = $db->registerUser($hasCookie);
    check((int)$user['id'] > 0 && $db->authenticateUser($username, 'example') === 'user', 'Registration or authentication failed.');

    $cart = new Cart();
    foreach (array(1, 2) as $routeId) {
        $flights = $db->getFlightsForSearch($routeId, '2026-10-29', '2026-10-29');
        check(count($flights) === 1, 'Expected one seeded flight.');
        $flightId = (int)$flights[0]['flight_id'];
        $flight = $db->getFlightForCart($flightId);
        $seats = $db->getSeatMapForFlight($flightId);
        check(count($seats) > 0, 'Seat map is empty.');
        $available = array_values(array_filter($seats, function ($seat) {
            return (int)$seat['is_booked'] === 0;
        }));
        check(count($available) > 0, 'No available test seats.');
        $flight['seatCount'] = 1;
        $flight['unitFare'] = $flight['price'];
        check($cart->addFlight($flight), 'Failed to add a flight.');
        check($cart->updateSeatSelections($flightId, array((int)$available[0]['seat_no'])), 'Failed to select a seat.');
    }
    check($cart->updatePassengers(array(array(
        'name' => 'Test Passenger', 'email' => 'test@example.test', 'passport' => '123456789'
    ))), 'Passenger details failed.');

    check($db->saveCustomerBookingState($username, $cart), 'Initial cart save failed.');
    check($db->saveCustomerBookingState($username, $cart), 'Cart upsert failed.');
    check(count($db->loadCustomerBookingState($username)->getCartElements()) === 2, 'Cart restore failed.');
    check($db->deleteCustomerBookingState($username), 'Cart deletion failed.');
    check($db->loadCustomerBookingState($username) === null, 'Cart deletion did not persist.');

    $result = $cart->recordBookings($username, $sessionId);
    check($result['success'], 'Multi-flight booking failed.');
    $stmt = $pdo->prepare(
        'SELECT COUNT(DISTINCT bf.booking_flight_id), COUNT(p.id)
         FROM booking b JOIN booking_flights bf ON bf.booking_id = b.booking_id
         JOIN passangers p ON p.booking_flight_id = bf.booking_flight_id
         WHERE b.payment_session_id = :session'
    );
    $stmt->execute(array(':session' => $sessionId));
    check($stmt->fetch(PDO::FETCH_NUM) == array(2, 2), 'Booking relationships are incorrect.');

    $retry = new Cart();
    $flight = $db->getFlightForCart((int)$flights[0]['flight_id']);
    $flight['seatCount'] = 1;
    $flight['unitFare'] = $flight['price'];
    check($retry->addFlight($flight), 'Failed to prepare duplicate-payment check.');
    $seats = $db->getSeatMapForFlight((int)$flight['flight_id']);
    $available = array_values(array_filter($seats, function ($seat) {
        return (int)$seat['is_booked'] === 0;
    }));
    check($retry->updateSeatSelections((int)$flight['flight_id'], array((int)$available[0]['seat_no'])), 'Failed to prepare retry seat.');
    check($retry->updatePassengers(array(array(
        'name' => 'Test Passenger', 'email' => 'test@example.test', 'passport' => '123456789'
    ))), 'Failed to prepare retry passenger.');
    check(!$retry->recordBookings($username, $sessionId)['success'], 'Duplicate payment was accepted.');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM booking WHERE payment_session_id = :session');
    $stmt->execute(array(':session' => $sessionId));
    check((int)$stmt->fetchColumn() === 1, 'Duplicate booking was persisted.');

    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO routes (source, dest, start, \"end\", price) VALUES ('test', 'test', '2026-01-01', '2026-01-02', 1)");
    $pdo->rollBack();
    check(!$pdo->query("SELECT 1 FROM routes WHERE source = 'test' AND dest = 'test'")->fetchColumn(), 'Rollback failed.');
    echo "PostgreSQL compatibility checks passed.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $stmt = $pdo->prepare('DELETE FROM passangers WHERE booking_flight_id IN
        (SELECT bf.booking_flight_id FROM booking_flights bf JOIN booking b ON b.booking_id = bf.booking_id WHERE b.payment_session_id = :session)');
    $stmt->execute(array(':session' => $sessionId));
    $stmt = $pdo->prepare('DELETE FROM booking_flights WHERE booking_id IN (SELECT booking_id FROM booking WHERE payment_session_id = :session)');
    $stmt->execute(array(':session' => $sessionId));
    $stmt = $pdo->prepare('DELETE FROM booking WHERE payment_session_id = :session');
    $stmt->execute(array(':session' => $sessionId));
    $stmt = $pdo->prepare('DELETE FROM "user" WHERE username = :username');
    $stmt->execute(array(':username' => $username));
}

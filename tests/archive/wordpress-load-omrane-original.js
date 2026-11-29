import http from 'k6/http';
import { check, sleep } from 'k6';

// BASE_URL is the only scenario variable: use the same script/profile for baseline and HA.
const BASE_URL = __ENV.BASE_URL;
if (!BASE_URL) throw new Error('Set BASE_URL, e.g. http://192.168.122.10 or https://192.168.122.100');

export const options = {
  insecureSkipTLSVerify: true, // Self-signed lab certificate; not a production policy.
  stages: [
    { duration: '20s', target: 10 },
    { duration: '40s', target: 30 },
    { duration: '20s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<2000'],
  },
};

export default function () {
  const response = http.get(`${BASE_URL}/`);
  check(response, { 'status is 200': (r) => r.status === 200 });
  sleep(0.2);
}

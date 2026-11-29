import http from 'k6/http';
import { check, sleep } from 'k6';

const network = JSON.parse(open('../ansible/group_vars/all/lab-network.json')).lab_network;
const BASE_URL = __ENV.BASE_URL || `http://${network.ips.web1}`;

export const options = {
  // The local lab uses self-signed certificates on its HTTPS VIP.
  insecureSkipTLSVerify: true,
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
  const res = http.get(`${BASE_URL}/`);
  check(res, { 'status is 200': (r) => r.status === 200 });
  sleep(0.2);
}

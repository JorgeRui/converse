import axios from 'axios';
import '../css/app.css';

const token = document.head.querySelector('meta[name="csrf-token"]');

if (token) {
    axios.defaults.headers.common['X-CSRF-TOKEN'] = token.content;
}

window.LaravelPackage.basePath = '/' + window.LaravelPackage.path;
